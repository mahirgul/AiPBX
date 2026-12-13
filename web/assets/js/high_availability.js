/* Page script of templates/views/high_availability/index.php */

(function () {
    'use strict';

    const root = document.getElementById('ha-root');
    if (!root) {
        return;
    }

    let pageData = {};
    try {
        pageData = JSON.parse(root.dataset.haPage || '{}');
    } catch (_) {
        pageData = {};
    }

    const TEXT = pageData.text || {};
    let pollTimer = null;
    let pendingOp = '';

    function toast(msg, type) {
        if (window.showFooterToast && msg) {
            window.showFooterToast(msg, type);
        }
    }

    function postHa(action, extra) {
        const body = new URLSearchParams(Object.assign({
            action: action,
            csrf_token: window.CSRF_TOKEN || ''
        }, extra || {}));
        return fetch('/api/high_availability.php', {
            method: 'POST',
            body: body
        }).then(function (r) {
            return r.json();
        });
    }

    function formatLag(lagSec) {
        if (lagSec === null || lagSec === undefined) {
            return TEXT.sync_none || 'Never';
        }
        if (lagSec < 60) {
            return (TEXT.seconds_ago || '%ds ago').replace('%d', String(lagSec));
        }
        return (TEXT.minutes_ago || '%dm ago').replace('%d', String(Math.floor(lagSec / 60)));
    }

    function renderStatus(payload) {
        if (!payload || !payload.success || !payload.status) {
            return;
        }
        const st = payload.status;
        const health = payload.health || { status: 'off', message: '' };
        const role = st.role || 'standalone';
        const vip = st.vip || {};
        const job = st.job || {};
        const jobState = job.state || 'idle';

        const roleClasses = {
            primary: 'ui-status-icon-pill status-info',
            standby: 'ui-status-icon-pill status-warning',
            standalone: 'ui-status-icon-pill status-muted'
        };
        const roleIcons = {
            primary: 'fas fa-crown',
            standby: 'fas fa-shield-halved',
            standalone: 'fas fa-server'
        };
        const healthClasses = {
            ok: 'ui-status-icon-pill status-success',
            warn: 'ui-status-icon-pill status-warning',
            fail: 'ui-status-icon-pill status-danger',
            off: 'ui-status-icon-pill status-muted'
        };
        const healthIcons = {
            ok: 'fas fa-check-circle',
            warn: 'fas fa-exclamation-circle',
            fail: 'fas fa-exclamation-triangle',
            off: 'fas fa-power-off'
        };
        const alertClasses = {
            ok: 'alert alert-success u-mb-16',
            warn: 'alert alert-warning u-mb-16',
            fail: 'alert alert-danger u-mb-16',
            off: 'alert alert-info u-mb-16'
        };

        const roleBadge = document.getElementById('ha-role-badge');
        if (roleBadge) {
            const roleTip = TEXT['role_' + role] || role;
            roleBadge.className = roleClasses[role] || roleClasses.standalone;
            roleBadge.setAttribute('data-tip', roleTip);
            roleBadge.setAttribute('aria-label', roleTip);
            const roleIcon = roleBadge.querySelector('i');
            if (roleIcon) {
                roleIcon.className = roleIcons[role] || roleIcons.standalone;
            }
        }

        const healthBadge = document.getElementById('ha-health-badge');
        if (healthBadge) {
            const healthTip = TEXT['health_label_' + health.status] || health.status;
            healthBadge.className = healthClasses[health.status] || healthClasses.off;
            healthBadge.setAttribute('data-tip', healthTip);
            healthBadge.setAttribute('aria-label', healthTip);
            const healthIcon = healthBadge.querySelector('i');
            if (healthIcon) {
                healthIcon.className = healthIcons[health.status] || healthIcons.off;
            }
        }

        const healthAlert = document.getElementById('ha-health-alert');
        if (healthAlert) {
            healthAlert.className = alertClasses[health.status] || alertClasses.off;
        }
        const healthMsg = document.getElementById('ha-health-message');
        if (healthMsg) {
            healthMsg.textContent = health.message || '';
        }

        const kpiRole = document.getElementById('ha-kpi-role');
        if (kpiRole) {
            kpiRole.textContent = TEXT['role_' + role] || role;
        }
        const kpiSync = document.getElementById('ha-kpi-sync');
        if (kpiSync) {
            kpiSync.textContent = st.last_sync_at > 0 ? formatLag(st.last_sync_lag_sec) : (TEXT.sync_none || 'Never');
        }
        const kpiPeer = document.getElementById('ha-kpi-peer');
        if (kpiPeer) {
            kpiPeer.textContent = (kpiPeer.textContent.split(':')[0] || 'Peer') + ': ' + (st.peer_host || '—');
        }
        const kpiFence = document.getElementById('ha-kpi-fence');
        if (kpiFence) {
            kpiFence.textContent = st.standby_fenced ? (TEXT.fenced_yes || 'Fenced') : (TEXT.fenced_no || 'Active');
        }
        const kpiVip = document.getElementById('ha-kpi-vip');
        if (kpiVip) {
            kpiVip.textContent = (kpiVip.textContent.split(':')[0] || 'VIP') + ': ' + (vip.enabled ? (vip.vip_cidr || '') : (TEXT.vip_disabled || 'Disabled'));
        }

        const rowPeerVer = document.getElementById('ha-row-peer-version');
        if (rowPeerVer) rowPeerVer.textContent = st.peer_version || '—';
        const rowInterval = document.getElementById('ha-row-interval');
        if (rowInterval) rowInterval.textContent = String(st.sync_interval_min || 5) + ' min';
        const rowSyncStatus = document.getElementById('ha-row-sync-status');
        if (rowSyncStatus) rowSyncStatus.textContent = st.last_sync_status || (TEXT.sync_none || 'Never');
        const rowSyncError = document.getElementById('ha-row-sync-error');
        if (rowSyncError) rowSyncError.textContent = st.last_sync_error || '—';
        const rowFencedUnits = document.getElementById('ha-row-fenced-units');
        if (rowFencedUnits) {
            const active = Array.isArray(st.fenced_units_active) ? st.fenced_units_active : [];
            rowFencedUnits.textContent = active.length ? active.join(', ') : (TEXT.none || 'None');
        }
        const rowVrrp = document.getElementById('ha-row-vrrp');
        if (rowVrrp) {
            rowVrrp.textContent = vip.enabled
                ? ((vip.vrrp_state || 'ACTIVE') + ' · ' + (vip.vip_cidr || ''))
                : (TEXT.vip_disabled || 'Disabled');
        }

        const pubkeyEl = document.getElementById('ha-local-pubkey');
        if (pubkeyEl) {
            pubkeyEl.textContent = st.pubkey || TEXT.pubkey_not_generated || 'Not generated yet';
        }
        const fpEl = document.getElementById('ha-local-fingerprint');
        if (fpEl) fpEl.textContent = st.pubkey_fingerprint || '';
        const genKeyBtn = document.getElementById('ha-gen-key-btn');
        if (genKeyBtn) genKeyBtn.hidden = !!st.pubkey;

        const wd = st.watchdog || {};
        const wdState = st.watchdog_state || {};
        const wdEnabled = !!wd.enabled;
        const wdPhase = wdState.phase || (wdEnabled ? 'watching' : 'disabled');
        const wdPhaseText = TEXT['wd_phase_' + wdPhase] || wdPhase;
        const fmtSec = function (v) {
            return (TEXT.seconds_short || '%ds').replace('%d', String(v || 0));
        };

        const rowWatchdog = document.getElementById('ha-row-watchdog');
        if (rowWatchdog) {
            if (wdEnabled) {
                const foTxt = (TEXT.wd_summary_failover || 'Failover %ds').replace('%d', String(wd.failover_timeout_sec || 20));
                const fbTxt = wd.auto_failback
                    ? (TEXT.wd_summary_failback_on || 'Failback %ds').replace('%d', String(wd.failback_stable_sec || 60))
                    : (TEXT.wd_summary_failback_off || 'Manual failback');
                rowWatchdog.textContent = foTxt + ' · ' + fbTxt + ' · ' + wdPhaseText;
            } else {
                rowWatchdog.textContent = TEXT.wd_summary_off || 'Disabled';
            }
        }

        const wdBadge = document.getElementById('ha-wd-badge');
        if (wdBadge) {
            wdBadge.className = 'badge ' + (wdEnabled ? 'badge-success' : 'badge-secondary') + ' u-fs-11';
            wdBadge.textContent = wdEnabled ? (TEXT.wd_enabled_badge || 'Enabled') : (TEXT.wd_disabled_badge || 'Disabled');
        }
        const wdPhaseEl = document.getElementById('ha-wd-phase');
        if (wdPhaseEl) wdPhaseEl.textContent = wdPhaseText;
        const wdTimersEl = document.getElementById('ha-wd-timers');
        if (wdTimersEl) {
            wdTimersEl.textContent = (TEXT.wd_outage_label || 'Outage') + ': '
                + fmtSec(wdState.peer_down_sec) + ' / ' + fmtSec(wd.failover_timeout_sec || 20)
                + ' · ' + (TEXT.wd_recovery_label || 'Recovery') + ': '
                + fmtSec(wdState.peer_stable_sec) + ' / ' + fmtSec(wd.failback_stable_sec || 60);
        }
        const wdEventEl = document.getElementById('ha-wd-last-event');
        if (wdEventEl) {
            wdEventEl.textContent = wdState.last_event || (TEXT.none || 'None');
        }
        const wdPrereqAlert = document.getElementById('ha-wd-prereq-alert');
        if (wdPrereqAlert) {
            wdPrereqAlert.hidden = (role !== 'standalone' && !!st.has_known_hosts);
        }
        const wdDisableBtn = document.getElementById('ha-wd-disable-btn');
        if (wdDisableBtn) wdDisableBtn.disabled = !wdEnabled;

        const keepalivedAlert = document.getElementById('ha-keepalived-missing');
        if (keepalivedAlert) keepalivedAlert.hidden = !!st.keepalived_installed;
        const installKaBtn = document.getElementById('ha-install-keepalived-btn');
        if (installKaBtn) installKaBtn.disabled = jobState === 'running' && job.op === 'install-keepalived';

        const running = jobState === 'running';
        const activeWdPhase = [
            'peer_down', 'failback_counting', 'waiting_idle',
            'promoting', 'failing_back', 'peer_and_quorum_down', 'self_fencing'
        ].indexOf(wdPhase) !== -1;
        const syncBtn = document.getElementById('ha-sync-btn');
        if (syncBtn) syncBtn.disabled = running || role !== 'primary';
        const promoteBtn = document.getElementById('ha-promote-open-btn');
        if (promoteBtn) promoteBtn.disabled = running || role === 'standalone';
        const demoteBtn = document.getElementById('ha-demote-open-btn');
        if (demoteBtn) demoteBtn.disabled = running || role === 'standalone';
        const disableBtn = document.getElementById('ha-disable-open-btn');
        if (disableBtn) disableBtn.disabled = running || role === 'standalone';
        const vipDisableBtn = document.getElementById('ha-vip-disable-btn');
        if (vipDisableBtn) vipDisableBtn.disabled = !vip.enabled;

        const jobStatusEl = document.getElementById('ha-job-status');
        if (jobStatusEl) {
            const stateText = TEXT['job_' + jobState] || jobState;
            jobStatusEl.textContent = stateText + (job.step ? ' — ' + job.step : '');
        }

        const logEl = document.getElementById('ha-log');
        if (logEl && typeof payload.log === 'string') {
            logEl.textContent = payload.log || '—';
            logEl.scrollTop = logEl.scrollHeight;
        }

        if (running || activeWdPhase) {
            startPolling();
        } else {
            stopPolling();
        }
    }

    function refreshStatus() {
        if (!root.isConnected) {
            stopPolling();
            return Promise.resolve();
        }
        return fetch('/api/high_availability.php?action=status', { cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(renderStatus)
            .catch(function () {});
    }

    function startPolling() {
        if (!pollTimer) {
            pollTimer = setInterval(refreshStatus, 3000);
        }
    }

    function stopPolling() {
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    function openConfirmPanel(op) {
        pendingOp = op;
        const panel = document.getElementById('ha-confirm-panel');
        const title = document.getElementById('ha-confirm-title');
        const warn = document.getElementById('ha-confirm-warning');
        const expected = document.getElementById('ha-confirm-expected');
        const phraseInput = document.getElementById('ha-confirm-phrase');
        const pwInput = document.getElementById('ha-confirm-password');
        const promoteOpts = document.getElementById('ha-promote-opts');
        const submitBtn = document.getElementById('ha-confirm-submit');

        if (!panel || !title || !warn || !expected || !phraseInput || !submitBtn) {
            return;
        }

        const phraseKey = 'confirm_phrase_' + op;
        const warnKey = 'confirm_warn_' + op;
        const btnKey = 'btn_' + op + '_go';

        expected.textContent = TEXT[phraseKey] || op.toUpperCase();
        warn.textContent = TEXT[warnKey] || '';
        submitBtn.textContent = TEXT[btnKey] || op;
        title.textContent = TEXT[btnKey] || op;
        phraseInput.value = '';
        if (pwInput) pwInput.value = '';
        if (promoteOpts) promoteOpts.hidden = op !== 'promote';

        panel.hidden = false;
        panel.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    function closeConfirmPanel() {
        const panel = document.getElementById('ha-confirm-panel');
        if (panel) panel.hidden = true;
        pendingOp = '';
    }

    const refreshBtn = document.getElementById('ha-refresh-btn');
    if (refreshBtn) {
        refreshBtn.addEventListener('click', function () {
            refreshStatus();
        });
    }

    const genKeyBtn = document.getElementById('ha-gen-key-btn');
    if (genKeyBtn) {
        genKeyBtn.addEventListener('click', function () {
            genKeyBtn.disabled = true;
            postHa('ensure_key').then(function (res) {
                toast(res.success ? res.message : (res.error || TEXT.request_failed), res.success ? 'success' : 'error');
                refreshStatus();
            }).catch(function () {
                toast(TEXT.request_failed || 'Request failed', 'error');
            }).finally(function () {
                genKeyBtn.disabled = false;
            });
        });
    }

    function bindScanHost(btnId, hostId, portId, targetId, fpId) {
        const btn = document.getElementById(btnId);
        if (!btn) return;
        btn.addEventListener('click', function () {
            const hostEl = document.getElementById(hostId);
            const portEl = document.getElementById(portId);
            const targetEl = document.getElementById(targetId);
            const fpEl = document.getElementById(fpId);
            const hostVal = hostEl ? hostEl.value.trim() : '';
            if (!hostVal) {
                toast(TEXT.err_scan_host_need_ip || 'Enter peer host first', 'warning');
                return;
            }
            btn.disabled = true;
            postHa('scan_host', {
                peer_host: hostVal,
                ssh_port: portEl ? portEl.value.trim() : '22'
            }).then(function (res) {
                if (!res.success) {
                    toast(res.error || TEXT.request_failed, 'error');
                    return;
                }
                if (targetEl && res.known_hosts) targetEl.value = res.known_hosts;
                if (fpEl && Array.isArray(res.fingerprints) && res.fingerprints.length) {
                    fpEl.textContent = (TEXT.label_fingerprint || 'Verified SHA-256 fingerprint') + ': ' + res.fingerprints.join(', ');
                }
                toast(res.message, 'success');
            }).catch(function () {
                toast(TEXT.request_failed || 'Request failed', 'error');
            }).finally(function () {
                btn.disabled = false;
            });
        });
    }

    bindScanHost('ha-pri-scan-btn', 'ha-pri-peer', 'ha-pri-port', 'ha-pri-known-hosts', 'ha-pri-scan-fp');
    bindScanHost('ha-stb-scan-btn', 'ha-stb-peer', 'ha-stb-port', 'ha-stb-known-hosts', 'ha-stb-scan-fp');

    const copyBtn = document.getElementById('ha-copy-pubkey-btn');
    if (copyBtn) {
        copyBtn.addEventListener('click', function () {
            const codeEl = document.getElementById('ha-local-pubkey');
            if (!codeEl) return;
            const val = (codeEl.textContent || '').trim();
            if (!val || !val.startsWith('ssh-')) return;
            if (window.UIHelper && typeof window.UIHelper.copyToClipboard === 'function') {
                window.UIHelper.copyToClipboard(val, TEXT.copied || 'Copied');
            }
        });
    }

    const syncBtn = document.getElementById('ha-sync-btn');
    if (syncBtn) {
        syncBtn.addEventListener('click', function () {
            syncBtn.disabled = true;
            postHa('sync').then(function (res) {
                toast(res.success ? res.message : (res.error || TEXT.request_failed), res.success ? 'success' : 'error');
                if (res.success) {
                    startPolling();
                    setTimeout(refreshStatus, 1000);
                } else {
                    syncBtn.disabled = false;
                }
            }).catch(function () {
                syncBtn.disabled = false;
                toast(TEXT.request_failed || 'Request failed', 'error');
            });
        });
    }

    const checkBtn = document.getElementById('ha-check-btn');
    if (checkBtn) {
        checkBtn.addEventListener('click', function () {
            checkBtn.disabled = true;
            postHa('check').then(function (res) {
                const box = document.getElementById('ha-check-result');
                const body = document.getElementById('ha-check-body');
                if (!res.success || !res.report) {
                    toast(res.error || TEXT.request_failed, 'error');
                    return;
                }
                const report = res.report;
                const statusClassMap = {
                    ok: 'alert alert-success u-mb-16',
                    warn: 'alert alert-warning u-mb-16',
                    fail: 'alert alert-danger u-mb-16'
                };
                if (box) {
                    box.className = statusClassMap[report.status] || 'alert alert-info u-mb-16';
                    box.hidden = false;
                }
                if (body) {
                    const issues = Array.isArray(report.issues) ? report.issues : [];
                    const titleLabel = TEXT['audit_' + report.status] || report.status;
                    let html = '<div class="u-fw-700 u-mb-4">' + escapeHtml(titleLabel) + ': ' + escapeHtml(report.summary || '') + '</div>';
                    if (issues.length) {
                        html += '<ul class="u-m-0 u-pl-20">';
                        issues.forEach(function (item) {
                            html += '<li class="u-fs-12">' + escapeHtml(item.level || '') + ': ' + escapeHtml(item.message || '') + '</li>';
                        });
                        html += '</ul>';
                    } else {
                        html += '<div class="u-fs-12">' + escapeHtml(TEXT.no_issues || 'No issues found') + '</div>';
                    }
                    body.innerHTML = html;
                }
                refreshStatus();
            }).catch(function () {
                toast(TEXT.request_failed || 'Request failed', 'error');
            }).finally(function () {
                checkBtn.disabled = false;
            });
        });
    }

    const promoteOpen = document.getElementById('ha-promote-open-btn');
    if (promoteOpen) promoteOpen.addEventListener('click', function () { openConfirmPanel('promote'); });
    const demoteOpen = document.getElementById('ha-demote-open-btn');
    if (demoteOpen) demoteOpen.addEventListener('click', function () { openConfirmPanel('demote'); });
    const disableOpen = document.getElementById('ha-disable-open-btn');
    if (disableOpen) disableOpen.addEventListener('click', function () { openConfirmPanel('disable'); });
    const confirmCancel = document.getElementById('ha-confirm-cancel');
    if (confirmCancel) confirmCancel.addEventListener('click', closeConfirmPanel);

    const switchoverChk = document.getElementById('ha-promote-switchover');
    const forceChk = document.getElementById('ha-promote-force');
    if (switchoverChk && forceChk) {
        switchoverChk.addEventListener('change', function () {
            if (switchoverChk.checked) forceChk.checked = false;
        });
        forceChk.addEventListener('change', function () {
            if (forceChk.checked) switchoverChk.checked = false;
        });
    }

    const confirmSubmit = document.getElementById('ha-confirm-submit');
    if (confirmSubmit) {
        confirmSubmit.addEventListener('click', function () {
            if (!pendingOp) return;
            const phraseInput = document.getElementById('ha-confirm-phrase');
            const pwInput = document.getElementById('ha-confirm-password');
            const extra = {
                confirm_phrase: phraseInput ? phraseInput.value : '',
                password: pwInput ? pwInput.value : ''
            };
            if (pendingOp === 'promote') {
                if (switchoverChk && switchoverChk.checked) extra.switchover = '1';
                if (forceChk && forceChk.checked) extra.force = '1';
                const oldIp = document.getElementById('ha-readdress-old');
                const newIp = document.getElementById('ha-readdress-new');
                if (oldIp && oldIp.value.trim() !== '') extra.readdress_old = oldIp.value.trim();
                if (newIp && newIp.value.trim() !== '') extra.readdress_new = newIp.value.trim();
            }

            confirmSubmit.disabled = true;
            const op = pendingOp;
            postHa(op, extra).then(function (res) {
                if (!res.success) {
                    toast(res.error || TEXT.request_failed, 'error');
                    if (res.relogin) window.location.href = '/login';
                    return;
                }
                toast(res.message, 'success');
                closeConfirmPanel();
                if (op !== 'disable') startPolling();
                setTimeout(refreshStatus, 1000);
            }).catch(function () {
                toast(TEXT.request_failed || 'Request failed', 'error');
            }).finally(function () {
                confirmSubmit.disabled = false;
            });
        });
    }

    function bindAjaxForm(formId, action) {
        const form = document.getElementById(formId);
        if (!form) return;
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            const submitBtn = form.querySelector('button[type="submit"]');
            if (submitBtn) submitBtn.disabled = true;
            const values = Object.fromEntries(new FormData(form));
            postHa(action, values).then(function (res) {
                toast(res.success ? res.message : (res.error || TEXT.request_failed), res.success ? 'success' : 'error');
                if (res.success) {
                    refreshStatus();
                }
            }).catch(function () {
                toast(TEXT.request_failed || 'Request failed', 'error');
            }).finally(function () {
                if (submitBtn) submitBtn.disabled = false;
            });
        });
    }

    bindAjaxForm('ha-init-primary-form', 'init_primary');
    bindAjaxForm('ha-init-standby-form', 'init_standby');
    bindAjaxForm('ha-vip-form', 'vip_configure');

    const wdReaddressChk = document.getElementById('ha-wd-readdress');
    const wdReaddressFields = document.getElementById('ha-wd-readdress-fields');
    if (wdReaddressChk && wdReaddressFields) {
        wdReaddressChk.addEventListener('change', function () {
            wdReaddressFields.hidden = !wdReaddressChk.checked;
        });
    }

    const wdForm = document.getElementById('ha-watchdog-form');
    if (wdForm) {
        wdForm.addEventListener('submit', function (event) {
            event.preventDefault();
            const submitBtn = wdForm.querySelector('button[type="submit"]');
            if (submitBtn) submitBtn.disabled = true;
            const values = {
                enabled: document.getElementById('ha-wd-enabled')?.checked ? '1' : '0',
                preferred_role: document.getElementById('ha-wd-preferred-role')?.value || 'primary',
                check_interval_sec: document.getElementById('ha-wd-interval')?.value || '5',
                failover_timeout_sec: document.getElementById('ha-wd-failover')?.value || '20',
                auto_failback: document.getElementById('ha-wd-auto-failback')?.checked ? '1' : '0',
                failback_stable_sec: document.getElementById('ha-wd-failback')?.value || '60',
                quorum_host: document.getElementById('ha-wd-quorum')?.value.trim() || '',
                failback_wait_idle: document.getElementById('ha-wd-wait-idle')?.checked ? '1' : '0',
                readdress_on_failover: document.getElementById('ha-wd-readdress')?.checked ? '1' : '0',
                failover_old_ip: document.getElementById('ha-wd-old-ip')?.value.trim() || '',
                failover_new_ip: document.getElementById('ha-wd-new-ip')?.value.trim() || ''
            };
            postHa('watchdog_configure', values).then(function (res) {
                toast(res.success ? res.message : (res.error || TEXT.request_failed), res.success ? 'success' : 'error');
                if (res.success) {
                    refreshStatus();
                }
            }).catch(function () {
                toast(TEXT.request_failed || 'Request failed', 'error');
            }).finally(function () {
                if (submitBtn) submitBtn.disabled = false;
            });
        });
    }

    const wdDisableBtn = document.getElementById('ha-wd-disable-btn');
    if (wdDisableBtn) {
        wdDisableBtn.addEventListener('click', function () {
            wdDisableBtn.disabled = true;
            postHa('watchdog_disable').then(function (res) {
                toast(res.success ? res.message : (res.error || TEXT.request_failed), res.success ? 'success' : 'error');
                if (res.success) {
                    const chk = document.getElementById('ha-wd-enabled');
                    if (chk) chk.checked = false;
                }
                refreshStatus();
            }).catch(function () {
                toast(TEXT.request_failed || 'Request failed', 'error');
            }).finally(function () {
                wdDisableBtn.disabled = false;
            });
        });
    }

    const installKaBtn = document.getElementById('ha-install-keepalived-btn');
    if (installKaBtn) {
        installKaBtn.addEventListener('click', function () {
            installKaBtn.disabled = true;
            postHa('install_keepalived').then(function (res) {
                toast(res.success ? res.message : (res.error || TEXT.request_failed), res.success ? 'success' : 'error');
                if (res.success) {
                    startPolling();
                    setTimeout(refreshStatus, 1000);
                } else {
                    installKaBtn.disabled = false;
                }
            }).catch(function () {
                installKaBtn.disabled = false;
                toast(TEXT.request_failed || 'Request failed', 'error');
            });
        });
    }

    const vipDisableBtn = document.getElementById('ha-vip-disable-btn');
    if (vipDisableBtn) {
        vipDisableBtn.addEventListener('click', function () {
            vipDisableBtn.disabled = true;
            postHa('vip_disable').then(function (res) {
                toast(res.success ? res.message : (res.error || TEXT.request_failed), res.success ? 'success' : 'error');
                refreshStatus();
            }).catch(function () {
                vipDisableBtn.disabled = false;
                toast(TEXT.request_failed || 'Request failed', 'error');
            });
        });
    }

    const wdInitState = pageData.status?.watchdog_state?.phase || '';
    const wdInitActive = [
        'peer_down', 'failback_counting', 'waiting_idle',
        'promoting', 'failing_back', 'peer_and_quorum_down', 'self_fencing'
    ].indexOf(wdInitState) !== -1;
    if (pageData.running || wdInitActive) {
        startPolling();
    }
})();
