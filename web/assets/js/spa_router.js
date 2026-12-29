/**
 * Single-Page Application (SPA) Router & Content Loading Engine (Flicker-Free & Loop-Protected)
 * Preserves Header, Sidebar, and WebRTC SIP Softphone WebSocket Connection across all page transitions.
 */

(function() {
    'use strict';

    if (window.SPA_ROUTER_INITIALIZED) {
        return;
    }
    window.SPA_ROUTER_INITIALIZED = true;

    let progressBar = null;

    // On rapid successive navigations (the user clicks a link and, before the
    // response arrives, clicks another link/form) two fetches could run in
    // parallel — whichever came back first was painted, so the screen could
    // keep the wrong (older) page even with the right URL in the address bar
    // (found in the 2026-08-21 audit). Every navigation/form submission gets
    // its own sequence number; when the response arrives it is checked to
    // still be the "latest request", otherwise it is silently dropped.
    let requestSeq = 0;
    let lastPathAndSearch = (window.location.pathname || '') + (window.location.search || '');
    const spaCleanups = new Set();

    const AUTH_EXCLUDED_PATHS = new Set([
        '/',
        '/index.php',
        '/login',
        '/login-2fa',
        '/logout',
        '/force-reset',
        '/reset-password',
        '/forgot-password',
        '/mobile-login',
        '/set-language',
        '/accept-license',
    ]);
    const AUTH_PAGE_PATHS = new Set([
        '/login',
        '/login-2fa',
        '/logout',
        '/force-reset',
        '/reset-password',
        '/forgot-password',
        '/mobile-login',
    ]);
    const AUTH_EXCLUDED_PREFIXES = [
        '/auth/',
        '/api/',
        '/chat/api/',
        '/provision',
        '/widget-api',
        '/meet',
        '/assets/',
        '/.well-known/',
    ];
    const STRIPPED_RETURN_PARAMS = new Set([
        'spa',
        'return_to',
        'timeout',
        'signed_out',
        'recovery',
        'logout',
    ]);
    const MAX_RETURN_TO_LEN = 512;
    const SESSION_POLL_MS = 60000;
    const SESSION_MIN_GAP_MS = 15000;

    let sessionRedirecting = false;
    let pendingSessionExpired = null;
    let sessionPollTimer = null;
    let sessionCheckInFlight = false;
    let lastSessionCheckAt = 0;

    function normalizePath(rawPath) {
        if (typeof rawPath !== 'string' || rawPath === '') return '';
        if (/[\x00-\x1f\x7f\\]/.test(rawPath) || rawPath.indexOf('..') !== -1 || rawPath.indexOf('//') !== -1) {
            return '';
        }
        if (rawPath[0] !== '/') return '';
        const trimmed = rawPath.replace(/\/+$/, '');
        return trimmed === '' ? '/' : trimmed;
    }

    function isAuthPagePath(rawPath) {
        const p = normalizePath(rawPath);
        if (!p) return false;
        return AUTH_PAGE_PATHS.has(p) || p === '/auth' || p.startsWith('/auth/');
    }

    function extractSafeReturnTo(loc) {
        if (!loc) return '';
        const path = normalizePath(loc.pathname || '');
        if (!path || path.toLowerCase().endsWith('.php') || AUTH_EXCLUDED_PATHS.has(path)) {
            return '';
        }
        for (let i = 0; i < AUTH_EXCLUDED_PREFIXES.length; i++) {
            const pref = AUTH_EXCLUDED_PREFIXES[i];
            if (path === pref.replace(/\/+$/, '') || path.startsWith(pref)) {
                return '';
            }
        }
        const rawSearch = typeof loc.search === 'string' ? loc.search : '';
        let cleanQuery = '';
        if (rawSearch && rawSearch[0] === '?') {
            if (/[\x00-\x1f\x7f\\]/.test(rawSearch)) return '';
            const parts = rawSearch.slice(1).split('&');
            const kept = [];
            for (let i = 0; i < parts.length; i++) {
                const part = parts[i];
                if (!part) continue;
                const eqIdx = part.indexOf('=');
                const rawKey = eqIdx === -1 ? part : part.slice(0, eqIdx);
                let decodedKey = rawKey;
                try { decodedKey = decodeURIComponent(rawKey); } catch (_) {}
                if (STRIPPED_RETURN_PARAMS.has(decodedKey.toLowerCase())) continue;
                kept.push(part);
            }
            cleanQuery = kept.join('&');
        }
        const full = cleanQuery ? (path + '?' + cleanQuery) : path;
        return full.length <= MAX_RETURN_TO_LEN ? full : '';
    }

    function buildExpiredLoginUrl(loc, timedOut) {
        const params = [];
        if (timedOut) params.push('timeout=1');
        const safeReturn = extractSafeReturnTo(loc);
        if (safeReturn) params.push('return_to=' + encodeURIComponent(safeReturn));
        return params.length ? ('/login?' + params.join('&')) : '/login';
    }

    function enrichLoginRedirectUrl(rawUrl) {
        if (!isSameOriginNavUrl(rawUrl)) return rawUrl;
        try {
            const orig = currentOrigin() || 'http://localhost';
            const parsed = new URL(rawUrl, orig);
            if (normalizePath(parsed.pathname) !== '/login') {
                return rawUrl;
            }
            if (/(?:^|[?&])return_to=/.test(parsed.search || '')) {
                return rawUrl;
            }
            const timedOut = /(?:^|[?&])timeout=1(?:&|$)/.test(parsed.search || '');
            return buildExpiredLoginUrl(window.location, timedOut);
        } catch (_) {
            return rawUrl;
        }
    }

    function handleSessionExpired(timedOut) {
        const curPath = (window.location && window.location.pathname) ? window.location.pathname : '';
        if (isAuthPagePath(curPath) || sessionRedirecting) {
            return false;
        }
        if (hasActiveCall()) {
            pendingSessionExpired = { timedOut: !!timedOut };
            scheduleSessionCheck(5000);
            return false;
        }
        sessionRedirecting = true;
        pendingSessionExpired = null;
        if (sessionPollTimer) {
            clearTimeout(sessionPollTimer);
            sessionPollTimer = null;
        }
        const target = buildExpiredLoginUrl(window.location, !!timedOut);
        window.location.href = target;
        return true;
    }

    function scheduleSessionCheck(delayMs) {
        if (sessionRedirecting || typeof setTimeout !== 'function') return;
        if (sessionPollTimer) clearTimeout(sessionPollTimer);
        sessionPollTimer = setTimeout(function() {
            sessionPollTimer = null;
            if (document.visibilityState === 'hidden') {
                scheduleSessionCheck(SESSION_POLL_MS);
                return;
            }
            checkSessionStatus(false);
        }, delayMs);
    }

    function checkSessionStatus(force) {
        const curPath = (window.location && window.location.pathname) ? window.location.pathname : '';
        if (sessionRedirecting || isAuthPagePath(curPath) || typeof fetch !== 'function') {
            return Promise.resolve(null);
        }
        if (pendingSessionExpired && !hasActiveCall()) {
            handleSessionExpired(pendingSessionExpired.timedOut);
            return Promise.resolve(false);
        }
        if (sessionCheckInFlight) {
            return Promise.resolve(null);
        }
        const now = Date.now();
        if (!force && lastSessionCheckAt > 0 && (now - lastSessionCheckAt) < SESSION_MIN_GAP_MS) {
            return Promise.resolve(null);
        }
        sessionCheckInFlight = true;
        lastSessionCheckAt = now;

        return fetch('/api/session_status.php', {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Accept': 'application/json' },
        })
        .then(function(res) {
            if (res.status === 401) {
                handleSessionExpired(true);
                return false;
            }
            if (!res.ok) {
                scheduleSessionCheck(SESSION_POLL_MS);
                return null;
            }
            return res.json().then(function(data) {
                if (data && data.authenticated === true) {
                    pendingSessionExpired = null;
                    const expSec = Number(data.expires_in);
                    const nextMs = (Number.isFinite(expSec) && expSec >= 0)
                        ? Math.min(SESSION_POLL_MS, Math.max(5000, expSec * 1000 + 1500))
                        : SESSION_POLL_MS;
                    scheduleSessionCheck(nextMs);
                    return true;
                }
                scheduleSessionCheck(SESSION_POLL_MS);
                return null;
            }).catch(function() {
                scheduleSessionCheck(SESSION_POLL_MS);
                return null;
            });
        })
        .catch(function() {
            scheduleSessionCheck(SESSION_POLL_MS);
            return null;
        })
        .finally(function() {
            sessionCheckInFlight = false;
        });
    }

    function initSessionWatcher() {
        const curPath = (window.location && window.location.pathname) ? window.location.pathname : '';
        if (isAuthPagePath(curPath) || !document.querySelector('.content-area')) {
            return;
        }
        scheduleSessionCheck(SESSION_POLL_MS);
        if (typeof document.addEventListener === 'function') {
            document.addEventListener('visibilitychange', function() {
                if (document.visibilityState === 'visible') {
                    checkSessionStatus(false);
                }
            });
        }
        if (typeof window.addEventListener === 'function') {
            window.addEventListener('focus', function() {
                checkSessionStatus(false);
            });
        }
    }

    window.handleSessionExpired = handleSessionExpired;
    window._buildExpiredLoginUrl = buildExpiredLoginUrl;
    window._spaCheckSessionStatus = checkSessionStatus;
    window._spaSyncCurrentUrl = function(rawUrl) {
        try {
            const parsed = new URL(rawUrl, currentOrigin() || 'http://localhost');
            lastPathAndSearch = parsed.pathname + parsed.search;
        } catch (_) {}
    };
    window._spaResetSessionStateForTest = function() {
        sessionRedirecting = false;
        pendingSessionExpired = null;
        lastSessionCheckAt = 0;
        sessionCheckInFlight = false;
        if (sessionPollTimer) {
            clearTimeout(sessionPollTimer);
            sessionPollTimer = null;
        }
    };

    window.registerSpaCleanup = function(fn) {
        if (typeof fn !== 'function') return function() {};
        spaCleanups.add(fn);
        return function() { spaCleanups.delete(fn); };
    };

    function runSpaCleanups(nextUrl) {
        const list = Array.from(spaCleanups);
        spaCleanups.clear();
        list.forEach(fn => {
            try { fn(nextUrl); } catch (e) { console.warn('[SPA Router] Cleanup error:', e); }
        });
        try {
            if (typeof document.dispatchEvent === 'function' && typeof CustomEvent === 'function') {
                document.dispatchEvent(new CustomEvent('spa:beforeNavigate', { detail: { url: nextUrl } }));
            }
        } catch (_) {}
    }

    function currentOrigin() {
        if (window.location && window.location.origin && window.location.origin !== 'null') {
            return window.location.origin;
        }
        try {
            if (window.location && window.location.href) {
                return new URL(window.location.href).origin;
            }
        } catch (_) {}
        return '';
    }

    function isSameOriginNavUrl(url) {
        if (typeof url !== 'string') return false;
        const raw = url.trim();
        if (!raw || /[\x00-\x1f\x7f\\]/.test(raw)) return false;
        const orig = currentOrigin();
        try {
            const parsed = new URL(raw, orig || 'http://localhost');
            if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return false;
            return !orig || parsed.origin === orig;
        } catch (_) {
            return false;
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initSPARouter);
    } else {
        initSPARouter();
    }

    function createProgressBar() {
        if (document.getElementById('spa-progress-bar')) return;
        progressBar = document.createElement('div');
        progressBar.id = 'spa-progress-bar';
        document.body.appendChild(progressBar);
    }

    function startProgress() {
        if (!progressBar) createProgressBar();
        if (progressBar) {
            progressBar.style.opacity = '1';
            progressBar.style.width = '35%';
        }
    }

    function completeProgress() {
        if (!progressBar) return;
        progressBar.style.width = '100%';
        setTimeout(function() {
            progressBar.style.opacity = '0';
            setTimeout(function() {
                progressBar.style.width = '0%';
            }, 300);
        }, 150);
    }

    function hasActiveCall() {
        return typeof window.headerHasActiveCall === 'function' && !!window.headerHasActiveCall();
    }

    function hardNavigateOrKeepCall(url) {
        if (!isSameOriginNavUrl(url)) {
            return false;
        }
        if (hasActiveCall()) {
            if (window.notify && typeof window.notify.error === 'function') {
                window.notify.error(typeof __ === 'function' ? __('js.common.connection_error') : 'Navigation failed while a call is active.');
            }
            return false;
        }
        window.location.href = url;
        return true;
    }
    window._spaHardNavigateOrKeepCall = hardNavigateOrKeepCall;

    function initSPARouter() {
        createProgressBar();
        window.loadSPAPage = loadSPAPage;
        lastPathAndSearch = (window.location.pathname || '') + (window.location.search || '');
        initSessionWatcher();

        // Intercept programmatic form.submit() calls so onchange="this.form.submit()" triggers SPA
        if (!HTMLFormElement.prototype._spaSubmitWrapped) {
            const origSubmit = HTMLFormElement.prototype.submit;
            HTMLFormElement.prototype.submit = function() {
                if (typeof this.requestSubmit === 'function') {
                    this.requestSubmit();
                } else {
                    origSubmit.call(this);
                }
            };
            HTMLFormElement.prototype._spaSubmitWrapped = true;
        }

        // Intercept all internal link clicks safely
        // Decide what to do for a same-origin anchor click (#215):
        // - data-spa-reload="current": refresh current URL (preserves active query filters)
        // - data-spa-reload="true": always reload target URL even when identical to current
        // - same path + search + non-empty different #hash: let browser handle native anchor scroll
        // - same path + search + stripping an existing #hash: replaceState & scroll to top without reload
        // - exact same URL (path + search + hash): no-op
        function decideSpaLinkAction(targetUrl, currentUrl, reloadMode) {
            if (reloadMode === 'current') {
                return { action: 'load', url: currentUrl.href, push: false };
            }
            const samePathAndSearch = targetUrl.pathname === currentUrl.pathname && targetUrl.search === currentUrl.search;
            if (reloadMode === 'true') {
                return { action: 'load', url: targetUrl.href, push: !samePathAndSearch };
            }
            if (samePathAndSearch) {
                if (targetUrl.hash !== '' && targetUrl.hash !== currentUrl.hash) {
                    return { action: 'native' };
                }
                if (targetUrl.hash === '' && currentUrl.hash !== '') {
                    return { action: 'strip-hash' };
                }
                return { action: 'noop' };
            }
            return { action: 'load', url: targetUrl.href, push: true };
        }
        window._decideSpaLinkAction = decideSpaLinkAction;

        document.body.addEventListener('click', function(e) {
            const anchor = e.target.closest('a');
            if (!anchor) return;

            const href = anchor.getAttribute('href');
            if (!href || href.startsWith('#') || href.startsWith('javascript:') || href.startsWith('tel:') || href.startsWith('mailto:')) {
                if (href && href.startsWith('#')) {
                    lastPathAndSearch = (window.location.pathname || '') + (window.location.search || '');
                }
                return;
            }

            // Skip external links, data-no-spa links, or file downloads
            if (anchor.target === '_blank' || anchor.hasAttribute('download') || anchor.getAttribute('data-no-spa') === 'true' || href.match(/\.(pdf|wav|tif|png|jpg|csv|zip)$/i)) {
                return;
            }

            const targetUrl = new URL(anchor.href, window.location.origin);
            if (targetUrl.origin !== window.location.origin) {
                return; // External domain
            }

            const decision = decideSpaLinkAction(targetUrl, window.location, anchor.getAttribute('data-spa-reload'));
            if (decision.action === 'native') {
                lastPathAndSearch = (window.location.pathname || '') + (window.location.search || '');
                return;
            }
            e.preventDefault();
            if (decision.action === 'strip-hash') {
                const cleanPathAndSearch = targetUrl.pathname + targetUrl.search;
                window.history.replaceState(null, '', cleanPathAndSearch);
                lastPathAndSearch = cleanPathAndSearch;
                const contentArea = document.querySelector('.content-area');
                if (contentArea && typeof contentArea.scrollTo === 'function') {
                    contentArea.scrollTo({ top: 0, behavior: 'instant' });
                }
                if (typeof window.scrollTo === 'function') {
                    window.scrollTo({ top: 0, behavior: 'instant' });
                }
                return;
            }
            if (decision.action === 'load') {
                loadSPAPage(decision.url, decision.push);
            }
        });

        // Intercept form submissions inside content area
        document.body.addEventListener('submit', function(e) {
            // A page's own handler said no: Cancel in onsubmit="return confirm(...)", or failed checks.
            if (e.defaultPrevented) return;

            const form = e.target;
            if (!form || form.getAttribute('data-no-spa') === 'true' || form.target === '_blank') {
                return;
            }
            // A button with its own target or address (Preview as a fax opens a picture in a new tab) is
            // the browser's to send: handled here, it was posted to the page's own form instead.
            const clicked = e.submitter;
            if (clicked && (clicked.getAttribute('data-no-spa') === 'true' || clicked.hasAttribute('formtarget') || clicked.hasAttribute('formaction'))) {
                return;
            }

            const contentArea = form.closest('.content-area');
            if (!contentArea) return;

            e.preventDefault();

            const method = (form.method || 'GET').toUpperCase();
            const formData = new FormData(form);
            // The clicked button's name/value: a plain submit sends it, FormData(form)
            // alone does not, so forms with several named buttons (Phones:
            // resync / reboot / new URL, Certificates, AI TTS…) reached the
            // server without telling which action was meant.
            const submitter = e.submitter;
            if (submitter && submitter.name && !submitter.disabled && submitter.form === form) {
                formData.append(submitter.name, submitter.value || '');
            }

            if (method === 'GET') {
                const actionAttr = form.getAttribute('action');
                let targetUrlObj;
                try {
                    targetUrlObj = new URL(actionAttr || window.location.pathname, window.location.origin);
                } catch(e) {
                    targetUrlObj = new URL(window.location.pathname, window.location.origin);
                }
                const params = new URLSearchParams(formData);
                targetUrlObj.search = params.toString();
                loadSPAPage(targetUrlObj.href, true);
                return;
            }

            const actionUrl = form.getAttribute('action') || window.location.href;
            startProgress();
            const mySeq = ++requestSeq;

            fetch(actionUrl, {
                method: method,
                headers: {
                    'X-SPA-Request': '1'
                },
                body: formData
            })
            .then(res => {
                // When the server returned an error page (403/419/500 etc.) or
                // an empty body, it used to silently replace .content-area —
                // the user could believe "saved" or the content went blank,
                // with no warning at all (found in the 2026-08-21 audit). Same
                // pattern as loadSPAPage(): on an HTTP error fall back to a hard
                // (full page) navigation.
                if (!res.ok) throw new Error('HTTP ' + res.status);
                if (!isHtmlResponse(res)) {
                    return downloadResponse(res, actionUrl).then(() => null);
                }
                const finalUrl = res.url || actionUrl;
                return res.text().then(html => ({ html, url: finalUrl }));
            })
            .then(data => {
                if (data === null) return; // a file was downloaded
                if (mySeq !== requestSeq) return; // a newer navigation has already started
                renderSPAPage(data.html, data.url, true, mySeq);
            })
            .catch(err => {
                console.error('SPA Form Handling Error:', err);
                if (mySeq !== requestSeq) return;
                completeProgress();
                hardNavigateOrKeepCall(actionUrl); // hard navigation only on an HTTP error (blocked during active call)
            });
        });

        // Handle Browser Back / Forward History Navigation
        window.addEventListener('popstate', function() {
            const currentPathAndSearch = (window.location.pathname || '') + (window.location.search || '');
            if (currentPathAndSearch === lastPathAndSearch) {
                return;
            }
            lastPathAndSearch = currentPathAndSearch;
            loadSPAPage(window.location.href, false);
        });
    }

    // A link or form may answer with a file (report PDF/Excel, recording...):
    // putting that into the page showed raw bytes. Anything that is not HTML
    // is saved as a download instead and the page stays where it was.
    function isHtmlResponse(res) {
        const type = (res.headers.get('Content-Type') || '').toLowerCase();
        const disposition = (res.headers.get('Content-Disposition') || '').toLowerCase();
        return type.includes('text/html') && !disposition.startsWith('attachment');
    }

    function downloadResponse(res, url) {
        const disposition = res.headers.get('Content-Disposition') || '';
        const m = disposition.match(/filename\*?=(?:UTF-8'')?"?([^";]+)"?/i);
        let name = m ? decodeURIComponent(m[1]) : '';
        if (!name) {
            try { name = new URL(url, window.location.origin).pathname.split('/').pop() || 'download'; } catch (e) { name = 'download'; }
        }
        return res.blob().then(blob => {
            const objectUrl = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = objectUrl;
            a.download = name;
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(objectUrl), 60000);
            completeProgress();
        });
    }

    function loadSPAPage(url, pushHistory) {
        if (!isSameOriginNavUrl(url)) {
            return;
        }
        startProgress();
        const mySeq = ++requestSeq;
        let finalUrl = url;

        fetch(url, {
            cache: 'no-cache',
            headers: {
                'X-SPA-Request': '1',
                'Cache-Control': 'no-cache'
            }
        })
        .then(res => {
            if (!res.ok) throw new Error('HTTP ' + res.status);
            if (!isHtmlResponse(res)) {
                return downloadResponse(res, url).then(() => null);
            }
            // res.url is the FINAL url after redirects (e.g. an expired session
            // lands on /login?timeout=1), not the link that was clicked.
            finalUrl = (res.url && isSameOriginNavUrl(res.url)) ? res.url : url;
            return res.text();
        })
        .then(html => {
            if (html === null) return; // a file was downloaded, the page stays as it is
            if (mySeq !== requestSeq) return; // a newer navigation has already started
            renderSPAPage(html, finalUrl, pushHistory, mySeq);
        })
        .catch(err => {
            console.error('SPA Router Fetch Failure:', err);
            if (mySeq !== requestSeq) return;
            completeProgress();
            hardNavigateOrKeepCall(url); // Only navigate on hard HTTP fail (blocked during active call)
        });
    }

    function ensurePageStylesheets(newContent) {
        if (!document.head || !newContent || typeof newContent.querySelectorAll !== 'function') {
            return null;
        }
        const links = Array.from(newContent.querySelectorAll('link[rel="stylesheet"][href]'));
        if (links.length === 0) {
            return null;
        }
        const orig = currentOrigin() || 'http://localhost';
        const existing = new Set();
        document.head.querySelectorAll('link[rel="stylesheet"][href]').forEach((el) => {
            try {
                existing.add(new URL(el.getAttribute('href'), orig).href);
            } catch (_) {}
        });
        const pending = [];
        links.forEach((lnk) => {
            const rawHref = lnk.getAttribute('href') || '';
            let absHref = '';
            try {
                absHref = new URL(rawHref, orig).href;
            } catch (_) {
                return;
            }
            if (existing.has(absHref)) {
                lnk.remove();
                return;
            }
            existing.add(absHref);
            const headLink = document.createElement('link');
            headLink.rel = 'stylesheet';
            headLink.href = rawHref;
            pending.push(new Promise((resolve) => {
                let done = false;
                const finish = () => {
                    if (done) return;
                    done = true;
                    resolve();
                };
                headLink.addEventListener('load', finish, { once: true });
                headLink.addEventListener('error', finish, { once: true });
                setTimeout(finish, 150);
            }));
            document.head.appendChild(headLink);
            lnk.remove();
        });
        return pending.length > 0 ? Promise.all(pending) : null;
    }

    function renderSPAPage(html, url, pushHistory, mySeq) {
        const seq = typeof mySeq === 'number' ? mySeq : requestSeq;
        const contentArea = document.querySelector('.content-area');
        if (!contentArea) {
            hardNavigateOrKeepCall(url);
            return;
        }

        // Close any open modal overlays
        document.querySelectorAll('.modal-overlay.active').forEach(modal => {
            modal.style.display = 'none';
            modal.classList.remove('active');
        });

        // Parse returned HTML
        const parser = new DOMParser();
        const doc = parser.parseFromString(html, 'text/html');

        // Extract inner page content. Pages without .content-area (login after a
        // session timeout, 2FA, password reset, 404) are not app pages: leave the
        // SPA with a full navigation to the final URL instead of injecting them
        // into the app shell (preserving active calls when possible).
        const newContent = doc.querySelector('.content-area');
        if (!newContent) {
            completeProgress();
            hardNavigateOrKeepCall(enrichLoginRedirectUrl(url));
            return;
        }
        
        // Extract title data
        const pageData = doc.querySelector('#spa-page-data');
        if (pageData && pageData.getAttribute('data-title')) {
            document.title = pageData.getAttribute('data-title');
        } else if (doc.title) {
            document.title = doc.title;
        }

        const commitSwap = () => {
            // Atomic DOM Swap
            requestAnimationFrame(() => {
                if (seq !== requestSeq) return;
                const prevPathname = (window.location && window.location.pathname) ? window.location.pathname : '';
                let nextPathname = prevPathname;
                try {
                    nextPathname = new URL(url, currentOrigin() || 'http://localhost').pathname;
                } catch (_) {}

                runSpaCleanups(url);
                contentArea.innerHTML = newContent.innerHTML;

                if (pushHistory && isSameOriginNavUrl(url)) {
                    window.history.pushState({ url: url }, '', url);
                }
                try {
                    const parsedUrl = new URL(url, window.location.origin);
                    lastPathAndSearch = parsedUrl.pathname + parsedUrl.search;
                } catch (_) {
                    lastPathAndSearch = (window.location.pathname || '') + (window.location.search || '');
                }

                // Initialize plugin tabs, enhance DataTables, and polish UI synchronously
                // before first paint so headers merge and tabs lock without flashing.
                if (typeof window.initPluginSettingsTabs === 'function') {
                    window.initPluginSettingsTabs(contentArea);
                }
                if (typeof window.enhanceAllDataTables === 'function') {
                    window.enhanceAllDataTables(contentArea);
                }
                if (typeof window.applySystemUiPolish === 'function') {
                    window.applySystemUiPolish(contentArea);
                }

                completeProgress();
                if (prevPathname !== nextPathname) {
                    if (typeof contentArea.scrollTo === 'function') {
                        contentArea.scrollTo({ top: 0, behavior: 'instant' });
                    }
                    window.scrollTo({ top: 0, behavior: 'instant' });
                }

                setTimeout(() => {
                    if (seq !== requestSeq) return;
                    updateActiveSidebarNav(url);
                    updatePendingSyncBadge(pageData);
                    // The user's own extension changed and was applied: the web phone moves to it.
                    if (pageData && pageData.getAttribute('data-pending-sync-count') === '0' && typeof headerPhoneFollowExtension === 'function') {
                        headerPhoneFollowExtension(pageData.getAttribute('data-user-ext') || '');
                    }
                    if (pageData && pageData.getAttribute('data-auto-apply') === '1' && typeof executeDirectPendingSync === 'function') {
                        executeDirectPendingSync(null, true);
                    }
                    if (pageData && pageData.getAttribute('data-menu-changed') === '1') {
                        refreshSidebarMenu(url);
                    }

                    // Wait for injected page scripts before firing spa:pageLoaded, dropping stale navigations.
                    executePageScripts(contentArea).then(() => {
                        if (seq !== requestSeq) return;
                        document.dispatchEvent(new CustomEvent('spa:pageLoaded', { detail: { url: url } }));
                    });
                }, 0);
            });
        };

        const cssReady = ensurePageStylesheets(newContent);
        if (cssReady) {
            cssReady.then(() => {
                if (seq !== requestSeq) return;
                commitSwap();
            });
        } else {
            commitSwap();
        }
    }

    // The SPA response carries only .content-area, so a page that changes the
    // menu itself (a plugin switched on or off) marks its response with
    // data-menu-changed; the full page is then fetched once and only its menu
    // is taken. Open groups and the active link are set again afterwards.
    function refreshSidebarMenu(url) {
        fetch(url, { credentials: 'same-origin' })
            .then(res => (res.ok && isHtmlResponse(res)) ? res.text() : null)
            .then(html => {
                if (!html) return;
                const doc = new DOMParser().parseFromString(html, 'text/html');
                let updated = false;
                const fresh = doc.querySelector('.nav-menu');
                const current = document.querySelector('.nav-menu');
                if (fresh && current) {
                    current.innerHTML = fresh.innerHTML;
                    updated = true;
                }
                const freshTopbar = doc.getElementById('topbar-nav-menu');
                const currentTopbar = document.getElementById('topbar-nav-menu');
                if (freshTopbar && currentTopbar) {
                    currentTopbar.innerHTML = freshTopbar.innerHTML;
                    updated = true;
                }
                // The Assistant link under the menu search comes and goes with the Assistant.
                const freshAsk = doc.getElementById('sidebar-ai-ask-link');
                const ask = document.getElementById('sidebar-ai-ask-link');
                const wrap = document.querySelector('.sidebar-search-wrap');
                if (ask && !freshAsk) ask.remove();
                if (!ask && freshAsk && wrap) wrap.appendChild(document.importNode(freshAsk, true));
                if (updated) {
                    updateActiveSidebarNav(url);
                }
            })
            .catch(() => {});
    }

    function findMatchingNavLink(links, currentPath) {
        let exact = null;
        let bestPrefix = null;
        let bestLen = -1;
        links.forEach(link => {
            let linkPath;
            try {
                linkPath = new URL(link.href, window.location.origin).pathname;
            } catch (_) {
                return;
            }
            const extra = (link.dataset.matchPaths || '').split(',').filter(Boolean);
            if (linkPath === currentPath || extra.includes(currentPath)) {
                exact = link;
                return;
            }
            const candidates = extra.length ? extra : [linkPath];
            for (const p of candidates) {
                if (p.length > 1 && currentPath.startsWith(p + '/') && p.length > bestLen) {
                    bestPrefix = link;
                    bestLen = p.length;
                }
            }
        });
        return exact || bestPrefix;
    }

    function updateActiveSidebarNav(url) {
        const parsedUrl = new URL(url, window.location.origin);
        const currentPath = parsedUrl.pathname;
        const navLinks = document.querySelectorAll('.nav-menu .nav-link');

        // Keep footer language selector redirect input in sync after SPA navigations
        document.querySelectorAll('.user-lang-form input[name="redirect"]').forEach(input => {
            input.value = parsedUrl.pathname + parsedUrl.search;
        });

        // Close mobile drawer overlay if open
        if (typeof closeMobileSidebar === 'function') {
            closeMobileSidebar();
        }

        const matchedNav = findMatchingNavLink(navLinks, currentPath);
        const activeGroup = matchedNav ? matchedNav.closest('.nav-group') : null;

        navLinks.forEach(link => {
            link.classList.toggle('active', link === matchedNav);
        });

        // Sync horizontal topbar nav when nav_menu widget is placed in header/footer
        const topbarLinks = document.querySelectorAll('.topbar-nav-menu .topbar-nav-item');
        if (topbarLinks.length) {
            const matchedTop = findMatchingNavLink(topbarLinks, currentPath);
            topbarLinks.forEach(link => link.classList.toggle('active', link === matchedTop));
            const topGroup = matchedTop ? matchedTop.closest('.topbar-nav-group') : null;
            document.querySelectorAll('.topbar-nav-group').forEach(g => {
                g.classList.toggle('has-active', g === topGroup);
            });
        }

        // Open active group only if sidebar is expanded, close all other groups for clean accordion state
        const sidebar = document.getElementById('app-sidebar');
        const isCollapsed = (sidebar && sidebar.classList.contains('collapsed')) || sessionStorage.getItem('sidebar_collapsed') === 'true';

        document.querySelectorAll('.nav-group').forEach(group => {
            if (!isCollapsed && activeGroup && group === activeGroup) {
                group.classList.add('open');
            } else {
                group.classList.remove('open');
            }
        });

        if (activeGroup && typeof window.switchSidebarSection === 'function') {
            const sec = activeGroup.getAttribute('data-section');
            if (sec) {
                window.switchSidebarSection(sec, false);
            }
        } else if (typeof window.applySidebarSection === 'function') {
            window.applySidebarSection();
        }
    }

    // The "Apply" badge in the sidebar sits OUTSIDE .content-area, so a normal
    // SPA content swap never refreshed it (2026-08-31, user finding) — we read
    // the data-pending-sync-count that header.php embeds in the SPA response
    // and update the badge here. The element always stays in the DOM (see
    // sidebar.php - #pending-sync-badge) and is only shown/hidden with
    // display:none/flex; so there is no need to rebuild the markup here, just
    // change the count and the visibility.
    function updatePendingSyncBadge(pageData) {
        if (!pageData) return;
        const countAttr = pageData.getAttribute('data-pending-sync-count');
        if (countAttr === null) return;

        const count = parseInt(countAttr, 10) || 0;

        // 1. Sidebar badge update
        const badge = document.getElementById('pending-sync-badge');
        if (badge) {
            const countSpan = document.getElementById('pending-sync-count');
            if (countSpan) countSpan.textContent = count;
            badge.style.display = count > 0 ? 'flex' : 'none';
        }

        // 2. Header (topbar) Apply button and dropdown update
        const headerContainer = document.getElementById('header-pending-sync-container');
        if (headerContainer) {
            const headerCount = document.getElementById('header-pending-sync-count');
            if (headerCount) headerCount.textContent = count;
            const dropdownCount = document.getElementById('header-sync-dropdown-count');
            if (dropdownCount) dropdownCount.textContent = count;
            headerContainer.style.display = count > 0 ? 'inline-flex' : 'none';
        }
    }

    function executePageScripts(container) {
        // Remove previous page-specific script tags to avoid duplicate executions
        document.querySelectorAll('script[data-page-script="true"]').forEach(s => s.remove());

        container.querySelectorAll('script').forEach(s => s.classList.add('spa-inert'));

        const scripts = container.querySelectorAll('script');
        const loadPromises = [];

        scripts.forEach(oldScript => {
            const src = oldScript.getAttribute('src') || '';

            // Ignore global setup scripts if present
            if (src.includes('header_phone.js') || src.includes('header_phone_') || src.includes('webrtc_ice.js') || src.includes('jssip.min.js') || src.includes('sip.min.js') || src.includes('spa_router.js') || src.includes('theme.js') || src.includes('nav.js') || src.includes('ui_helper.js')) {
                return;
            }

            if (src) {
                const baseSrc = src.split('?')[0];
                const escSrc = (window.CSS && typeof window.CSS.escape === 'function')
                    ? window.CSS.escape(baseSrc)
                    : baseSrc.replace(/["\\]/g, '\\$&');
                document.querySelectorAll(`script[src*="${escSrc}"]`).forEach(s => s.remove());

                const newScript = document.createElement('script');
                Array.from(oldScript.attributes).forEach(attr => {
                    if (attr.name === 'class') return;
                    let val = attr.value || '';
                    if (attr.name === 'src') {
                        val = val.replace(/^["'\\]+|["'\\]+$/g, '').trim();
                    }
                    newScript.setAttribute(attr.name, val);
                });
                newScript.setAttribute('data-page-script', 'true');
                // A script made by createElement runs as soon as it arrives, in any order. A page
                // whose script needs a library before it then broke on the first visit only: the
                // fax editor never appeared, because fax_send.js ran before quill.js.
                newScript.async = false;

                // Scripts with src load ASYNCHRONOUSLY in the browser — a
                // promise is added to wait for the load/error result (see the
                // note at the caller).
                loadPromises.push(new Promise((resolve) => {
                    newScript.addEventListener('load', resolve);
                    newScript.addEventListener('error', resolve);
                }));

                document.head.appendChild(newScript);
            } else {
                const newScript = document.createElement('script');
                Array.from(oldScript.attributes).forEach(attr => {
                    if (attr.name === 'class') return;
                    newScript.setAttribute(attr.name, attr.value);
                });
                newScript.setAttribute('data-page-script', 'true');
                newScript.appendChild(document.createTextNode(oldScript.innerHTML));
                const runInline = () => {
                    try {
                        document.body.appendChild(newScript); // inline script: appendChild runs it synchronously
                    } catch (scriptErr) {
                        console.error('[SPA Router] Inline script execution error:', scriptErr);
                    }
                };
                if (loadPromises.length === 0) {
                    runInline();
                } else {
                    const waitPrev = Promise.all(loadPromises.slice());
                    loadPromises.push(waitPrev.then(runInline));
                }
            }
        });

        return Promise.all(loadPromises);
    }

    // Expose SPA function
    window.loadSPAPage = loadSPAPage;

})();
