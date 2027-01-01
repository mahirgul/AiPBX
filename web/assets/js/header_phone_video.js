/* Video call controls & topbar quick-dial helpers (split from header_phone.js). */

// =========================================================================
// 6b. VIDEO CALLS (Admin -> Asterisk -> Video; window.VIDEO_CALLS)
// =========================================================================

// The ringing call offers video (set when it comes in).
var headerIncomingVideo = false;
// Name or number shown on the video window.
var headerVideoPeer = "";

function headerVideoAllowed() {
    return !!(window.VIDEO_CALLS && window.VIDEO_CALLS.enabled) && (localStorage.getItem("phone_mode") || "webrtc") !== "sip";
}

// getUserMedia limits from the admin settings.
function headerVideoConstraint() {
    const v = window.VIDEO_CALLS || {};
    const parts = String(v.resolution || "1280x720").split("x").map(Number);
    const fps = Number(v.fps) || 24;
    return { width: { ideal: parts[0], max: parts[0] }, height: { ideal: parts[1], max: parts[1] }, frameRate: { ideal: fps, max: fps } };
}

// The offer of an incoming call (newRTCSession's request) has an active video stream.
function headerOfferHasVideo(request) {
    const body = request ? String(request.body || "") : "";
    return /(^|\n)m=video [1-9]/.test(body);
}

// The camera can really be opened (not only present: it may be busy or refused).
function headerCameraAvailable() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) return Promise.resolve(false);
    return navigator.mediaDevices.getUserMedia({ video: true })
        .then((stream) => {
            stream.getTracks().forEach((t) => t.stop());
            return true;
        })
        .catch(() => false);
}

// Floating window: the other side's picture, our own camera small in the corner.
function headerVideoPanel() {
    let panel = document.getElementById("headerVideoPanel");
    if (panel) return panel;
    panel = document.createElement("div");
    panel.id = "headerVideoPanel";
    const fsLabel = escapeHtml(__("js.phone.fullscreen"));
    panel.innerHTML = `
        <video id="headerRemoteVideo" autoplay playsinline muted></video>
        <video id="headerLocalVideo" autoplay playsinline muted></video>
        <div id="headerVideoName"></div>
        <button type="button" onclick="headerVideoFullscreen()" data-tip="${fsLabel}" aria-label="${fsLabel}" class="header-video-fullscreen">
            <i class="fas fa-expand"></i>
        </button>`;
    document.body.appendChild(panel);
    return panel;
}

function headerShowVideoPanel(name) {
    const panel = headerVideoPanel();
    const label = document.getElementById("headerVideoName");
    if (label && name) label.textContent = name;
    panel.style.display = "block";
    headerUpdateLocalPreview();
}

// A video track shows only once pictures arrive (a rejected video stream
// gives a track that never unmutes, and no black window).
function headerAttachRemoteVideo(track, stream) {
    const show = () => {
        if (track && track.readyState === "ended") return;
        if (typeof headerHasLiveWebRtcSession === "function" && !headerHasLiveWebRtcSession()) return;
        headerShowVideoPanel(headerVideoPeer);
        const el = document.getElementById("headerRemoteVideo");
        if (el) {
            el.srcObject = stream;
            el.play().catch(() => {});
        }
    };
    if (track.muted) track.addEventListener("unmute", show, { once: true });
    else show();
}

function headerLocalVideoSender() {
    const pc = headerJsSipSession && headerJsSipSession.connection;
    if (!pc || typeof pc.getSenders !== "function") return null;
    return pc.getSenders().find((s) => s.track && s.track.kind === "video") || null;
}

function headerUpdateLocalPreview() {
    const sender = headerLocalVideoSender();
    const btn = document.getElementById("header-camera-btn");
    if (btn) btn.style.display = sender ? "" : "none";
    if (!sender) return;
    headerVideoPanel().style.display = "block";
    const el = document.getElementById("headerLocalVideo");
    if (el) {
        el.srcObject = new MediaStream([sender.track]);
        el.style.display = "block";
        el.play().catch(() => {});
    }
}

// Camera off/on during the call: the stream stays, the other side sees black.
function headerPhoneToggleCamera() {
    const sender = headerLocalVideoSender();
    if (!sender) return;
    sender.track.enabled = !sender.track.enabled;
    const btn = document.getElementById("header-camera-btn");
    if (btn) btn.innerHTML = sender.track.enabled ? '<i class="fas fa-video"></i>' : '<i class="fas fa-video-slash"></i>';
    const el = document.getElementById("headerLocalVideo");
    if (el) el.style.opacity = sender.track.enabled ? "1" : "0.25";
}

function headerVideoFullscreen() {
    const panel = document.getElementById("headerVideoPanel");
    if (!panel) return;
    if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
    else if (panel.requestFullscreen) panel.requestFullscreen().catch(() => {});
}

function headerHideVideo() {
    const panel = document.getElementById("headerVideoPanel");
    if (panel) {
        if (document.fullscreenElement === panel) document.exitFullscreen().catch(() => {});
        panel.style.display = "none";
        ["headerRemoteVideo", "headerLocalVideo"].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                el.srcObject = null;
                if (id === "headerLocalVideo") {
                    el.style.display = "none";
                    el.style.opacity = "1";
                }
            }
        });
        const label = document.getElementById("headerVideoName");
        if (label) label.textContent = "";
    }
    const btn = document.getElementById("header-camera-btn");
    if (btn) {
        btn.style.display = "none";
        btn.innerHTML = '<i class="fas fa-video"></i>';
    }
}

// =========================================================================
// 7. AUTOCOMPLETE & QUICK DIAL INPUT
// =========================================================================

var autocompleteUserMoved = false;

function rankHeaderAutocompleteMatch(item, val) {
    const ext = String(item.extension || "").toLowerCase();
    const name = String(item.full_name || "").toLowerCase();
    if (ext === val) return 0;
    if (ext.startsWith(val)) return 1;
    if (name.startsWith(val)) return 2;
    return 3;
}

// Address book entries come from the same search as the transfer box
// (api/phonebook_search.php), after the extensions, once two characters are typed.
var headerQuickDialBookSeq = 0;
var headerQuickDialBookTimer = null;

// Which of the user's own devices can place a call ({web, sip, mob}), asked again after 20 s.
// With a desk phone or the app available, each result offers one icon per device.
var headerOwnDevices = null;
var headerOwnDevicesAt = 0;
var headerOwnDevicesAsking = null;

function headerLoadOwnDevices() {
    if (headerOwnDevices && Date.now() - headerOwnDevicesAt < 20000) return Promise.resolve(headerOwnDevices);
    if (headerOwnDevicesAsking) return headerOwnDevicesAsking;
    // UIHelper is a top-level const (ui_helper.js), not a window property.
    if (typeof UIHelper === "undefined" || typeof UIHelper.ccGet !== "function" || window.CAN_USE_AMI_CALL_CONTROL === false) {
        return Promise.resolve(null);
    }
    headerOwnDevicesAsking = UIHelper.ccGet("own_devices")
        .then(data => {
            headerOwnDevices = data && data.success && data.devices ? data.devices : null;
            headerOwnDevicesAt = Date.now();
            return headerOwnDevices;
        })
        .catch(() => null)
        .finally(() => { headerOwnDevicesAsking = null; });
    return headerOwnDevicesAsking;
}

/** The devices a result offers: none unless the desk phone or the app can place the call. */
function headerCallFromChoices() {
    const d = headerOwnDevices;
    if (!d || !(d.sip || d.mob)) return [];
    return [["web", "fa-desktop", "js.phone.call_from_web"], ["sip", "fa-phone-alt", "js.phone.call_from_desk"], ["mob", "fa-mobile-alt", "js.phone.call_from_app"]]
        .filter(c => d[c[0]]);
}

function headerPhoneCallFrom(device, number) {
    const target = String(number || "").replace(/[^0-9+*#]/g, "");
    const input = document.getElementById("header-quick-dial-input");
    const dropdown = document.getElementById("header-autocomplete-dropdown");
    cancelHeaderQuickDialBookSearch();
    if (dropdown) dropdown.style.display = "none";
    autocompleteUserMoved = false;
    selectedAutocompleteIndex = -1;
    if (!target) return;
    if (input) input.value = target;
    const display = document.getElementById("header-phone-display");
    if (display) display.value = target;
    if (device === "web") {
        headerPhoneMakeCall(false, "webrtc");
    } else if (device === "sip" || device === "mob") {
        headerPhoneMakeCallAMI(target, device);
    }
}

function cancelHeaderQuickDialBookSearch() {
    clearTimeout(headerQuickDialBookTimer);
    headerQuickDialBookTimer = null;
    headerQuickDialBookSeq++;
}

function handleHeaderQuickDialInput(val) {
    const dropdown = document.getElementById("header-autocomplete-dropdown");
    if (!dropdown) return;

    autocompleteUserMoved = false;
    cancelHeaderQuickDialBookSearch();
    const seq = headerQuickDialBookSeq;
    val = val.trim().toLowerCase();
    if (!val) {
        selectedAutocompleteIndex = -1;
        dropdown.style.display = "none";
        return;
    }
    const list = window.SYSTEM_EXTENSIONS || [];
    if (!list.length && typeof window.ensureSystemExtensions === "function") {
        window.ensureSystemExtensions().then((loaded) => {
            const inp = document.getElementById("header-quick-dial-input");
            if (seq === headerQuickDialBookSeq && inp && inp.value.trim().toLowerCase() === val && Array.isArray(loaded) && loaded.length) {
                handleHeaderQuickDialInput(inp.value);
            }
        });
    }

    const exts = list.filter(item => {
        const extMatch = item.extension && String(item.extension).toLowerCase().includes(val);
        const nameMatch = item.full_name && item.full_name.toLowerCase().includes(val);
        return extMatch || nameMatch;
    }).sort((a, b) => rankHeaderAutocompleteMatch(a, val) - rankHeaderAutocompleteMatch(b, val))
      .slice(0, 8)
      .map(item => ({ number: String(item.extension || "").trim(), name: String(item.full_name || item.extension || "").trim(), sub: "" }));
    renderHeaderQuickDial(dropdown, exts, val);
    if (!headerOwnDevices || Date.now() - headerOwnDevicesAt >= 20000) {
        headerLoadOwnDevices().then(() => {
            const inp = document.getElementById("header-quick-dial-input");
            const shown = headerQuickDialItems.length ? headerQuickDialItems : exts;
            if (seq === headerQuickDialBookSeq && inp && inp.value.trim().toLowerCase() === val && shown.length) {
                renderHeaderQuickDial(dropdown, shown, val);
            }
        });
    }

    if (val.length < 2 || typeof fetch !== "function") return;
    headerQuickDialBookTimer = setTimeout(() => {
        fetch("/api/phonebook_search.php?q=" + encodeURIComponent(val), { credentials: "same-origin" })
            .then(r => (r && r.ok === false ? null : r.json()))
            .then(data => {
                const inp = document.getElementById("header-quick-dial-input");
                if (seq !== headerQuickDialBookSeq || !inp || inp.value.trim().toLowerCase() !== val) return;
                const seen = new Set(exts.map(e => e.number));
                const book = [];
                ((data && data.contacts) || []).forEach(c => (c.numbers || []).forEach(n => {
                    const number = String(n.number || "").trim();
                    if (!number || seen.has(number)) return;
                    seen.add(number);
                    book.push({ number, name: String(c.name || number), sub: [c.company, n.label].filter(Boolean).join(" · ") });
                }));
                if (book.length) renderHeaderQuickDial(dropdown, exts.concat(book.slice(0, 8)), val);
            })
            .catch(() => {});
    }, 250);
}

var headerQuickDialItems = [];

function renderHeaderQuickDial(dropdown, items, val) {
    headerQuickDialItems = items;
    if (items.length === 0) {
        selectedAutocompleteIndex = -1;
        dropdown.style.display = "none";
        return;
    }
    if (autocompleteUserMoved) {
        selectedAutocompleteIndex = Math.min(selectedAutocompleteIndex, items.length - 1);
    } else {
        const isDialable = /^[0-9+*#]+$/.test(val);
        const hasExactMatch = items[0].number.toLowerCase() === val;
        selectedAutocompleteIndex = (!isDialable || hasExactMatch) ? 0 : -1;
    }
    const choices = headerCallFromChoices();
    if (dropdown.classList) dropdown.classList.toggle("header-autocomplete-wide", choices.length > 0);
    let html = "";
    items.forEach((item, idx) => {
        const rawName = item.name || item.number;
        const safeName = escapeHtml(rawName);
        const safeNum = escapeHtml(item.number);
        // The number is read back from the row's data-ext, like selectHeaderAutocomplete(); the
        // device is one of the three fixed words above.
        const icons = choices.map(([device, icon, title]) =>
            `<button type="button" class="header-autocomplete-from" data-tip="${escapeHtml(__(title))}" aria-label="${escapeHtml(__(title))}" onclick="event.stopPropagation(); headerPhoneCallFrom('${device}', this.closest('.header-autocomplete-item').dataset.ext)"><i class="fas ${icon}"></i></button>`
        ).join("");
        const parts = rawName.split(/\s+/).filter(Boolean);
        const initials = parts.length >= 2
            ? (parts[0][0] + parts[parts.length - 1][0]).toUpperCase()
            : rawName.slice(0, 2).toUpperCase();
        const safeInit = escapeHtml(initials || "#");
        const sub = item.sub ? `<span class="header-autocomplete-sub">${escapeHtml(item.sub)}</span>` : "";
        const isSelected = idx === selectedAutocompleteIndex;
        html += `<div class="header-autocomplete-item${isSelected ? ' selected' : ''}" role="option" aria-selected="${isSelected ? 'true' : 'false'}" data-ext="${safeNum}" data-idx="${idx}" onmouseenter="hoverHeaderAutocompleteItem(${idx})" onclick="selectHeaderAutocomplete(this.dataset.ext)">
            <span class="header-autocomplete-main">
                <span class="header-autocomplete-avatar">${safeInit}</span>
                <span class="header-autocomplete-text"><span class="header-autocomplete-name">${safeName}</span>${sub}</span>
            </span>
            ${icons ? `<span class="header-autocomplete-devices">${icons}</span>` : ""}
            <span class="header-autocomplete-ext">${safeNum}</span>
        </div>`;
    });

    dropdown.setAttribute("role", "listbox");
    dropdown.innerHTML = html;
    dropdown.style.display = "block";
}

function hoverHeaderAutocompleteItem(idx) {
    const dropdown = document.getElementById("header-autocomplete-dropdown");
    if (!dropdown) return;
    autocompleteUserMoved = true;
    selectedAutocompleteIndex = idx;
    highlightHeaderAutocompleteItem(dropdown.querySelectorAll(".header-autocomplete-item"), false);
}

function selectHeaderAutocomplete(ext) {
    const input = document.getElementById("header-quick-dial-input");
    const dropdown = document.getElementById("header-autocomplete-dropdown");
    cancelHeaderQuickDialBookSearch();
    if (input) input.value = ext;
    if (dropdown) dropdown.style.display = "none";
    autocompleteUserMoved = false;
    selectedAutocompleteIndex = -1;
    headerQuickDialCall();
}

function submitHeaderQuickDial() {
    const dropdown = document.getElementById("header-autocomplete-dropdown");
    const items = dropdown ? dropdown.querySelectorAll(".header-autocomplete-item") : [];
    const isVisible = dropdown && dropdown.style.display !== "none";
    cancelHeaderQuickDialBookSearch();
    const input = document.getElementById("header-quick-dial-input");
    const rawVal = input ? input.value.trim() : "";
    const isDialable = /^[0-9+*#]+$/.test(rawVal);
    if (isVisible && items.length > 0 && (!isDialable || autocompleteUserMoved)) {
        let targetExt = "";
        if (selectedAutocompleteIndex >= 0 && items[selectedAutocompleteIndex]) {
            targetExt = items[selectedAutocompleteIndex].getAttribute("data-ext");
        } else if (items[0]) {
            targetExt = items[0].getAttribute("data-ext");
        }
        if (targetExt && input) {
            input.value = targetExt;
        }
    }
    if (dropdown) dropdown.style.display = "none";
    autocompleteUserMoved = false;
    selectedAutocompleteIndex = -1;
    headerQuickDialCall();
    if (rawVal && input && typeof input.blur === "function") {
        input.blur();
    }
}

function handleHeaderQuickDialSubmit(e) {
    if (e && typeof e.preventDefault === "function") e.preventDefault();
    submitHeaderQuickDial();
    return false;
}

function handleHeaderQuickDialKeydown(e) {
    const dropdown = document.getElementById("header-autocomplete-dropdown");
    const items = dropdown ? dropdown.querySelectorAll(".header-autocomplete-item") : [];
    const isVisible = dropdown && dropdown.style.display !== "none";

    if (e.key === "ArrowDown") {
        if (items.length > 0 && isVisible) {
            e.preventDefault();
            autocompleteUserMoved = true;
            selectedAutocompleteIndex = selectedAutocompleteIndex < 0 ? 0 : (selectedAutocompleteIndex + 1) % items.length;
            highlightHeaderAutocompleteItem(items, true);
        }
    } else if (e.key === "ArrowUp") {
        if (items.length > 0 && isVisible) {
            e.preventDefault();
            autocompleteUserMoved = true;
            selectedAutocompleteIndex = selectedAutocompleteIndex <= 0 ? items.length - 1 : selectedAutocompleteIndex - 1;
            highlightHeaderAutocompleteItem(items, true);
        }
    } else if (e.key === "Tab") {
        if (isVisible && items.length > 0 && selectedAutocompleteIndex >= 0 && items[selectedAutocompleteIndex]) {
            const input = document.getElementById("header-quick-dial-input");
            const targetExt = items[selectedAutocompleteIndex].getAttribute("data-ext");
            if (targetExt && input) {
                e.preventDefault();
                cancelHeaderQuickDialBookSearch();
                input.value = targetExt;
                dropdown.style.display = "none";
                autocompleteUserMoved = false;
                selectedAutocompleteIndex = -1;
            }
        }
    } else if (e.key === "Enter") {
        if (typeof e.preventDefault === "function") e.preventDefault();
        if (e.isComposing || e.keyCode === 229) {
            return;
        }
        submitHeaderQuickDial();
    } else if (e.key === "Escape") {
        cancelHeaderQuickDialBookSearch();
        if (dropdown) dropdown.style.display = "none";
        autocompleteUserMoved = false;
        selectedAutocompleteIndex = -1;
    }
}

function highlightHeaderAutocompleteItem(items, scrollIntoView) {
    items.forEach((item, idx) => {
        const active = idx === selectedAutocompleteIndex;
        item.classList.toggle("selected", active);
        item.setAttribute("aria-selected", active ? "true" : "false");
        if (active && scrollIntoView && typeof item.scrollIntoView === "function") {
            item.scrollIntoView({ block: "nearest" });
        }
    });
}

function headerQuickDialCall(withVideo) {
    const input = document.getElementById("header-quick-dial-input");
    const target = input ? input.value.trim() : "";
    if (!target) {
        if (window.notify) window.notify.warning(__('js.phone.enter_number'));
        return;
    }
    const display = document.getElementById("header-phone-display");
    if (display) display.value = target;
    if (withVideo !== true) {
        headerPhoneMakeCall(false);
        return;
    }
    headerCameraAvailable().then((ok) => {
        if (!ok && window.notify) window.notify.warning(__("js.phone.no_camera"));
        headerPhoneMakeCall(ok);
    });
}

function toggleUserProfileDropdown(e) {
    if (e) e.stopPropagation();
    const dropdown = document.getElementById("userProfileDropdown");
    const arrow = document.getElementById("user-dropdown-arrow");
    if (dropdown) {
        const isVisible = dropdown.style.display === "block";
        dropdown.style.display = isVisible ? "none" : "block";
        if (arrow) arrow.style.transform = isVisible ? "rotate(0deg)" : "rotate(180deg)";
    }
}

