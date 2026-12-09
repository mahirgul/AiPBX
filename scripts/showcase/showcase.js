/*
 * AiPBX static showcase (aipbx.bid/demo): the portal's own pages with made-up data, no server.
 * Nothing leaves the browser: API calls are answered from the answers recorded at export
 * (window.DEMO_API) or by the small call simulator below, forms that would save do nothing, and
 * phone/chat connections are never opened.
 */
(function () {
    'use strict';
    const API = window.DEMO_API || {};
    const realFetch = window.fetch.bind(window);
    const demoRoot = location.pathname.match(/^\/demo\/(en|tr|de)(?:\/|$)/)?.[1];
    const languages = new Set(['en', 'tr', 'de']);
    const READ_ONLY_MSG = {
        en: 'Read-only demo — changes are not saved.',
        tr: 'Salt okunur demo — değişiklikler kaydedilmez.',
        de: 'Schreibgeschützte Demo — Änderungen werden nicht gespeichert.',
    };
    const readOnlyText = () => READ_ONLY_MSG[demoRoot] || READ_ONLY_MSG.en;
    let lastNoticeAt = 0;
    let lastUserAction = 0;
    const markUserAction = () => { lastUserAction = Date.now(); };
    document.addEventListener('pointerdown', markUserAction, true);
    document.addEventListener('keydown', markUserAction, true);
    document.addEventListener('click', markUserAction, true);
    document.addEventListener('submit', markUserAction, true);

    function notifyReadOnly() {
        const nowMs = Date.now();
        if (nowMs - lastNoticeAt < 400) return;
        lastNoticeAt = nowMs;
        const msg = readOnlyText();
        const container = document.getElementById('footer-toast-container');
        if (container && container.parentElement && container.parentElement.id === 'app-footer-bar') {
            document.body.appendChild(container);
        }
        if (typeof window.showFooterToast === 'function') {
            window.showFooterToast(msg, 'info', 4500);
            return;
        }
        let el = document.getElementById('demo-readonly-toast');
        if (!el) {
            el = document.createElement('div');
            el.id = 'demo-readonly-toast';
            el.setAttribute('role', 'status');
            el.setAttribute('aria-live', 'polite');
            el.style.cssText = 'position:fixed;left:50%;bottom:56px;transform:translateX(-50%);z-index:1300;background:#0f172a;color:#f8fafc;border:1px solid #38bdf8;border-radius:999px;padding:8px 16px;font-size:12px;font-weight:600;box-shadow:0 8px 24px rgba(0,0,0,0.35);max-width:90vw;';
            document.body.appendChild(el);
        }
        el.textContent = msg;
        el.style.display = 'block';
        clearTimeout(el._timer);
        el._timer = setTimeout(() => { el.style.display = 'none'; }, 4500);
    }

    // --- a small call centre that keeps moving ---
    const agents = [
        { extension: '1002', full_name: 'Mehmet Kaya', queues: ['sales', 'support'] },
        { extension: '1003', full_name: 'John Carter', queues: ['sales', 'vip'] },
        { extension: '1006', full_name: 'Sofia Rossi', queues: ['sales', 'support'] },
        { extension: '1001', full_name: 'Anna Weber', queues: ['billing'] },
        { extension: '1005', full_name: 'Lukas Braun', queues: ['billing'] },
    ];
    const queues = { sales: 'Sales', support: 'Technical support', billing: 'Billing', vip: 'Key accounts' };
    const callers = ['+15550142', '+15550155', '+15550163', '+15550171', '+15550120', '+447700900123', '+447700900456', '+15550188'];
    const pick = (a) => a[Math.floor(Math.random() * a.length)];
    const now = () => Math.floor(Date.now() / 1000);
    let seq = 0;
    let calls = [];       // { id, caller, queue, start, answered, agent }
    const stats = { total: 37, answered: 31, missed: 4, processed: 1240 };
    const paused = { '1005': { reason: 'Lunch', since: now() - 900 } };

    function tick() {
        const t = now();
        // A new caller now and then.
        if (calls.length < 6 && Math.random() < 0.45) {
            calls.push({ id: ++seq, caller: pick(callers), queue: pick(Object.keys(queues)), start: t, answered: 0, agent: null });
            stats.total++;
        }
        for (const c of calls) {
            if (!c.agent && t - c.start > 4 + Math.random() * 20) {
                const free = agents.filter((a) => a.queues.includes(c.queue) && !paused[a.extension] && !calls.some((x) => x.agent === a.extension));
                if (free.length) { c.agent = pick(free).extension; c.answered = t; stats.answered++; }
            }
        }
        // Calls end; one in ten callers gives up waiting.
        calls = calls.filter((c) => {
            if (c.agent && t - c.answered > 20 + Math.random() * 90) { stats.processed++; return false; }
            if (!c.agent && t - c.start > 40 && Math.random() < 0.1) { stats.missed++; return false; }
            return true;
        });
    }
    tick(); tick(); tick();
    setInterval(tick, 3000);

    const fmt = (s) => { s = Math.max(0, s); const m = Math.floor(s / 60); return String(m).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0'); };
    const waiting = () => calls.filter((c) => !c.agent).map((c) => ({ caller: c.caller, caller_num: c.caller, channel: 'PJSIP/trunk-' + c.id, queue: c.queue, queue_name: c.queue, queue_title: queues[c.queue], wait_time: now() - c.start }));
    const active = () => calls.filter((c) => c.agent).map((c) => ({ caller: c.caller, caller_num: c.caller, channel: 'PJSIP/' + c.agent + '-' + c.id, exten: c.agent, queue: c.queue, queue_name: c.queue, queue_title: queues[c.queue], duration: now() - c.answered }));

    const live = {
        '/chat/api/conversations': () => ({ success: true, conversations: [
            { id: 1, type: 'group', title: 'Dispatch', last_message_text: 'The afternoon schedule is ready.',
                last_message_at: new Date().toISOString(), unread_count: 1, member_count: 5, my_role: 'member' },
            { id: 2, type: 'group', title: 'Customer support', last_message_text: 'Thanks for the update.',
                last_message_at: new Date().toISOString(), unread_count: 0, member_count: 3, my_role: 'member' },
        ] }),
        '/chat/api/contacts': () => ({ success: true, contacts: agents.map(agent => ({
            extension: agent.extension, full_name: agent.full_name, role: 'cc_agent', is_online: true, unread_count: 0,
        })) }),
        '/api/dashboard_live.php': () => {
            const n = calls.length;
            return { success: true, active_calls: n, active_channels: n * 2 + 1, calls_processed: stats.processed, queue_waiting: waiting().length,
                today_total: stats.total, today_answered: stats.answered, today_missed: stats.missed,
                trunk_usage: [{ title: 'Main carrier (SIP)', in_use: Math.min(n, 30), max: 30 }, { title: 'Backup carrier', in_use: n > 4 ? 1 : 0, max: 10 }, { title: 'SBC over TLS', in_use: 0, max: 0 }] };
        },
        get_live_calls: () => ({ success: true, calls: waiting(), waiting_calls: waiting(), active_calls: active() }),
        get_board_stats: (base) => {
            const w = waiting();
            return Object.assign({}, base, { success: true, waiting_calls: w.length, max_wait: w.reduce((m, c) => Math.max(m, c.wait_time), 0),
                total_calls: stats.total, answered_calls: stats.answered, missed_calls: stats.missed,
                agents_logged_in: agents.length, agents_available: agents.filter((a) => !paused[a.extension] && !calls.some((c) => c.agent === a.extension)).length, agents_total: agents.length });
        },
        get_supervisor_agents: () => ({ success: true, agents: agents.map((a) => {
            const c = calls.find((x) => x.agent === a.extension);
            const p = paused[a.extension];
            return { extension: a.extension, full_name: a.full_name, queues: a.queues, is_logged_in: true, is_paused: !!p, pause_reason: p ? p.reason : '',
                pause_duration: p ? fmt(now() - p.since) : '', is_in_call: !!c, is_ringing: false, call_partner: c ? c.caller : '', connected_number: c ? c.caller : '',
                duration_formatted: c ? fmt(now() - c.answered) : '' };
        }) }),
    };

    const pqcProbePayload = () => ({
        success: true,
        ok: true,
        demo: true,
        host: 'pbx.northwind.example',
        port: 443,
        protocol: 'TLSv1.3',
        cipher: 'TLS_AES_256_GCM_SHA384',
        group: 'X25519MLKEM768',
        pq_negotiated: true,
        mode: 'hybrid',
        pqc_group: 'X25519MLKEM768',
        negotiated_tls: 'TLSv1.3',
        message: 'Demo PQC TLS probe: Hybrid X25519MLKEM768 active on HTTPS/WSS (:443) and TURNS (:5349); SIP TLS (:5061) retains TLS 1.2/1.3 desk-phone compatibility.',
        endpoints: [
            { name: 'Portal & WebRTC WSS', port: 443, protocol: 'TLS 1.3', pqc_mode: 'hybrid', key_exchange: 'X25519MLKEM768', status: 'ok' },
            { name: 'coturn TURNS', port: 5349, protocol: 'TLS 1.3', pqc_mode: 'hybrid', key_exchange: 'X25519MLKEM768', status: 'ok' },
            { name: 'SIP TLS (PJSIP)', port: 5061, protocol: 'TLS 1.2 / 1.3', pqc_mode: 'classical-compat', key_exchange: 'X25519 / ECDHE', status: 'ok' },
        ],
    });
    const pluginIsolationPayload = (u, action) => {
        const slug = (u && u.searchParams.get('slug')) || 'demo';
        if (action === 'logs') {
            return {
                success: true,
                demo: true,
                logs: '[demo] systemd unit aipbx-plugin-' + slug + '.service active (running)\n[demo] DynamicUser=yes ProtectSystem=strict NoNewPrivileges=yes PrivateNetwork=yes\n[demo] Unix IPC bound at /run/aipbx-plugins/' + slug + '/plugin.sock (TLS terminated at edge proxy)',
            };
        }
        return {
            success: true,
            demo: true,
            status: {
                isolated: true,
                unit: 'aipbx-plugin-' + slug + '.service',
                active_state: 'active',
                sub_state: 'running',
                socket_exists: true,
                health_ok: true,
                socket: '/run/aipbx-plugins/' + slug + '/plugin.sock',
                user: 'DynamicUser',
                protect_system: 'strict',
                private_network: true,
            },
        };
    };
    const haStatusPayload = () => ({
        success: true,
        demo: true,
        status: {
            role: 'standalone',
            peer_host: '',
            ssh_port: 22,
            has_peer_pubkey: false,
            has_known_hosts: false,
            promoted_at: 0,
            pubkey: 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIDemoOnlyKeyMaterial000000000000000000000 aipbx-ha',
            pubkey_fingerprint: 'SHA256:DemoOnlyKeyFingerprint00000000000000000000',
            sync_interval_min: 5,
            sync_media: false,
            last_sync_at: 0,
            last_sync_attempt_at: 0,
            last_sync_status: '',
            last_sync_lag_sec: null,
            last_sync_bytes: 0,
            last_sync_duration_ms: 0,
            last_sync_error: '',
            version: '1.83.0',
            peer_version: '',
            peer_role: '',
            standby_fenced: false,
            fenced_units_active: ['asterisk.service', 'aipbx-chat.service', 'aipbx-signaling.service'],
            vip: { enabled: false, interface: '', vip_cidr: '', virtual_router_id: 51, priority: 100, unicast_peer: '', vrrp_state: '', vrrp_updated_at: 0 },
            keepalived_installed: false,
            watchdog: {
                enabled: false,
                preferred_role: 'primary',
                check_interval_sec: 5,
                failover_timeout_sec: 20,
                auto_failback: false,
                failback_stable_sec: 60,
                failback_wait_idle: true,
                quorum_host: '',
                readdress_on_failover: false,
                failover_old_ip: '',
                failover_new_ip: '',
                service_active: false,
            },
            watchdog_state: {
                phase: 'disabled',
                peer_down_sec: 0,
                peer_stable_sec: 0,
                last_probe_ok: null,
                last_ping_ok: null,
                last_probe_at: 0,
                last_probe_role: '',
                last_probe_error: '',
                quorum_ok: null,
                waiting_idle: false,
                active_calls: 0,
                last_event: '',
                last_event_at: 0,
            },
            job: { state: 'idle', op: '', step: '', updated_at: '' },
        },
        health: { status: 'ok', message: 'Standalone mode (HA not enabled in static demo)' },
        log: '[demo] aipbx-ha status: standalone\n',
    });
    const isProbeAction = (action) => /^(probe[_-]?(tls|pqc)?|tls[_-]?probe|pqc[_-]?probe)$/i.test(action || '');
    const isBackupReadAction = (action) => /^(status|list|storage[_-]?test|remote[_-]?list|snapshot[_-]?list)$/i.test(action || '');
    const isPluginStatusAction = (action) => /^(status|logs|isolation[_-]?status|worker[_-]?status|runtime[_-]?status)$/i.test(action || '');
    function extractAction(u, initBody) {
        const q = u.searchParams.get('action') || u.searchParams.get('do') || '';
        if (q) return q;
        if (!initBody) return '';
        if (typeof FormData !== 'undefined' && initBody instanceof FormData) {
            return String(initBody.get('action') || initBody.get('do') || '');
        }
        if (typeof URLSearchParams !== 'undefined' && initBody instanceof URLSearchParams) {
            return String(initBody.get('action') || initBody.get('do') || '');
        }
        if (typeof initBody === 'string') {
            const trimmed = initBody.trim();
            if (trimmed.startsWith('{')) {
                try { const j = JSON.parse(trimmed); return String(j.action || j.do || ''); } catch {}
            }
            try { return String(new URLSearchParams(trimmed).get('action') || ''); } catch {}
        }
        return '';
    }
    function renderProbeSummary(target) {
        if (!target) return;
        let box = document.getElementById('demo-pqc-probe-result');
        if (!box) {
            box = document.createElement('div');
            box.id = 'demo-pqc-probe-result';
            box.className = 'alert alert-info mt-3';
            box.setAttribute('role', 'status');
            target.appendChild(box);
        }
        box.textContent = pqcProbePayload().message;
    }

    // --- answers instead of the server ---
    function answer(method, url) {
        const u = new URL(url, location.href);
        const path = u.pathname.replace(/^\/demo\/[a-z]+/, '') || '/';
        const action = u.searchParams.get('action');
        if (live[path]) return live[path]();
        if (action && live[action]) {
            const recorded = API[`GET ${path}${u.search}`];
            return live[action](recorded ? JSON.parse(recorded) : {});
        }
        if (/sip_credentials|qr_code|passkey/.test(path)) return { success: false };
        if (path === '/api/notices.php') return { success: true, count: 0, open: [], recent: [] };
        const key = `${method} ${path}${u.search}`;
        if (API[key]) return API[key];
        const prefix = `${method} ${path}`;
        const near = Object.keys(API).find((k) => k === prefix || k.startsWith(prefix + '?'));
        if (near) return API[near];
        if (isProbeAction(action) && /certificates|tls_probe|tls_policy/i.test(path)) return pqcProbePayload();
        if (/\/tls_probe\.php$/i.test(path)) return pqcProbePayload();
        if (path === '/api/backup.php' && action === 'status') {
            return { success: true, age_installed: true, restic_installed: true, backups: [], schedules: [], storages: [], snapshots: [], restore_history: [] };
        }
        if (path === '/api/high_availability.php' && action === 'status') {
            return haStatusPayload();
        }
        if (/plugin_service\.php$|\/plugins|plugin_isolation/i.test(path) && isPluginStatusAction(action)) {
            return pluginIsolationPayload(u, action);
        }
        return { success: true, data: [], items: [], rows: [] };
    }
    const localRead = (url, method) => {
        const u = new URL(url, location.href);
        return demoRoot && u.origin === location.origin && (method === 'GET' || method === 'HEAD')
            && u.pathname.startsWith('/demo/' + demoRoot + '/') && !u.pathname.includes('/api/')
            && !u.searchParams.has('poll');
    };
    const body = (a) => (typeof a === 'string' ? a : JSON.stringify(a));
    function canned(method, url, initBody) {
        const u = new URL(url, location.href);
        const path = u.pathname.replace(/^\/demo\/[a-z]+/, '') || '/';
        const local = u.origin === location.origin;
        const read = method === 'GET' || method === 'HEAD';
        if (read && local) {
            return { status: 200, text: body(answer(method, url)) };
        }
        if (local) {
            const action = extractAction(u, initBody);
            if ((/certificates|tls_probe|tls_policy/i.test(path) && isProbeAction(action)) || /\/tls_probe\.php$/i.test(path)) {
                return { status: 200, text: body(pqcProbePayload()) };
            }
            if (path === '/api/backup.php' && isBackupReadAction(action)) {
                return { status: 200, text: body({ success: true, ok: true, age_installed: true, restic_installed: true, message: readOnlyText(), items: [], snapshots: [], backups: [] }) };
            }
            if (path === '/api/high_availability.php' && action === 'status') {
                return { status: 200, text: body(haStatusPayload()) };
            }
            if (/plugin_service\.php$|\/plugins|plugin_isolation/i.test(path) && isPluginStatusAction(action)) {
                return { status: 200, text: body(pluginIsolationPayload(u, action)) };
            }
        }
        if (!read && Date.now() - lastUserAction < 1500) {
            notifyReadOnly();
        }
        return { status: 403, text: body({ success: false, error: readOnlyText() }) };
    }

    window.fetch = function (input, init) {
        const url = input instanceof Request ? input.url : String(input);
        const method = ((init && init.method) || (input && input.method) || 'GET').toUpperCase();
        if (localRead(url, method)) return realFetch(input, { ...init, cache: 'no-cache' });
        const { status, text } = canned(method, url, init && init.body);
        return Promise.resolve(new Response(method === 'HEAD' ? null : text, { status, headers: { 'Content-Type': 'application/json' } }));
    };

    const xOpen = XMLHttpRequest.prototype.open;
    const xSend = XMLHttpRequest.prototype.send;
    XMLHttpRequest.prototype.open = function (method, url) {
        method = String(method).toUpperCase();
        this._demo = localRead(url, method) ? null : { method, url };
        return xOpen.apply(this, arguments);
    };
    XMLHttpRequest.prototype.send = function (payload) {
        if (!this._demo) return xSend.apply(this, arguments);
        const { status, text } = canned(this._demo.method, this._demo.url, payload);
        const def = (k, v) => Object.defineProperty(this, k, { value: v, configurable: true });
        def('readyState', 4); def('status', status); def('responseText', text); def('response', text);
        setTimeout(() => { this.onreadystatechange && this.onreadystatechange(); this.onload && this.onload(); this.dispatchEvent(new Event('load')); this.dispatchEvent(new Event('loadend')); }, 30);
    };

    // No phone, chat or event connections.
    class Quiet {
        constructor() { this.readyState = 0; }
        send() {} close() {} addEventListener() {} removeEventListener() {}
    }
    window.WebSocket = Quiet;
    window.EventSource = Quiet;
    navigator.sendBeacon = () => false;
    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('.user-lang-form option').forEach(option => {
            if (!languages.has(option.value)) option.remove();
        });
    });
    function changeLanguage(form) {
        const lang = form.matches('.user-lang-form') && form.elements.lang?.value;
        if (languages.has(lang) && lang !== demoRoot) {
            const path = location.pathname.replace(/^\/demo\/(?:en|tr|de)/, '');
            location.assign('/demo/' + lang + path + location.search);
        }
    }
    HTMLFormElement.prototype.submit = function () {
        if (this.matches('.user-lang-form')) {
            changeLanguage(this);
            return;
        }
        if ((this.method || 'get').toLowerCase() !== 'get') {
            notifyReadOnly();
        }
    };

    // Forms that would save are blocked with a visible read-only notice; GET search forms still work locally.
    document.addEventListener('submit', function (e) {
        const f = e.target;
        if (f.matches('.user-lang-form')) {
            e.preventDefault();
            e.stopImmediatePropagation();
            changeLanguage(f);
            return;
        }
        if ((f.method || 'get').toLowerCase() !== 'get') {
            e.preventDefault();
            e.stopImmediatePropagation();
            const submitAct = (e.submitter && e.submitter.value) || (f.elements.action && f.elements.action.value) || '';
            const formUrl = f.getAttribute('action') || location.pathname;
            if (/certificates|tls/i.test(formUrl) && isProbeAction(submitAct)) {
                renderProbeSummary(f.parentElement || f);
                return;
            }
            notifyReadOnly();
        }
    }, true);
    // Sign-out and server downloads stay on the demo page with a read-only notice.
    document.addEventListener('click', function (e) {
        const a = e.target.closest && e.target.closest('a[href]');
        if (a && /\/(logout|api\/)/.test(a.getAttribute('href'))) {
            e.preventDefault();
            e.stopImmediatePropagation();
            notifyReadOnly();
            return;
        }
        const dlBtn = e.target.closest && e.target.closest('#bk-rows button[data-act="download"]');
        if (dlBtn) {
            e.preventDefault();
            e.stopImmediatePropagation();
            notifyReadOnly();
        }
    }, true);
})();
