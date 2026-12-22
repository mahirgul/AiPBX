(function () {
    'use strict';

    function initNetcfgCountdown() {
        const banner = document.getElementById('netcfgPendingBanner');
        if (!banner || banner.dataset.netcfgBound === '1') {
            return;
        }
        banner.dataset.netcfgBound = '1';

        const textEl = document.getElementById('netcfgPendingText');
        const tpl = banner.dataset.pendingTpl || '';
        let secondsLeft = Math.max(0, parseInt(banner.dataset.secondsLeft || '0', 10) || 0);
        let pollTicks = 0;

        function renderSeconds() {
            if (!textEl || !tpl) {
                return;
            }
            textEl.textContent = tpl.replace('%d', String(secondsLeft));
        }

        renderSeconds();

        const timer = window.setInterval(function () {
            if (!document.body.contains(banner)) {
                window.clearInterval(timer);
                return;
            }
            if (secondsLeft > 0) {
                secondsLeft -= 1;
                renderSeconds();
            }
            pollTicks += 1;
            if (pollTicks % 5 === 0 || secondsLeft === 0) {
                fetch('/network-settings?ajax=netcfg_status', {
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json' }
                })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (data) {
                        if (!data || !data.change) {
                            return;
                        }
                        if (data.change.state !== 'pending') {
                            window.clearInterval(timer);
                            window.location.reload();
                            return;
                        }
                        if (typeof data.change.seconds_left === 'number') {
                            secondsLeft = Math.max(0, Math.floor(data.change.seconds_left));
                            renderSeconds();
                        }
                    })
                    .catch(function () {
                        // Network may be switching over to the new IP; keep ticking cleanly.
                    });
            }
        }, 1000);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initNetcfgCountdown);
    } else {
        initNetcfgCountdown();
    }
    if (!window._netcfgSpaBound) {
        window._netcfgSpaBound = true;
        document.addEventListener('spa:pageLoaded', initNetcfgCountdown);
    }
})();
