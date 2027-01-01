/**
 * Plugin summary cards on Call Center → Operator (PluginManager::operatorSummaryCards()).
 *
 * Each card ([data-plugin-card]) names the plugin's summary address (/apps/<slug>?summary=1,
 * signed in, built by the server). This script asks for it, draws the items with textContent
 * only and follows only links to the plugin's own page (/apps/<slug> or /apps/<slug>?focus=<ref>).
 * It asks again every minute while the page is visible, and waits longer after errors.
 */
(function () {
    'use strict';

    const REFRESH_MS = 60000;
    const MAX_BACKOFF_MS = 600000;
    const timers = window.__pluginSummaryTimers || (window.__pluginSummaryTimers = new Map());

    /** Only the plugin's own page: /apps/<slug>, optionally with ?focus=<ref>. */
    function safeHref(slug, href) {
        const base = '/apps/' + slug;
        if (href === base) return href;
        const m = /^\?focus=([A-Za-z0-9._:%-]{1,200})$/.exec(String(href || '').slice(base.length));
        if (!String(href || '').startsWith(base) || !m) return base;
        let ref = '';
        try { ref = decodeURIComponent(m[1]); } catch (_) { return base; }
        return /^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/.test(ref) ? base + '?focus=' + encodeURIComponent(ref) : base;
    }

    function templateText(card, name) {
        const tpl = card.querySelector('template[data-plugin-' + name + ']');
        return tpl ? String(tpl.content ? tpl.content.textContent : tpl.textContent).trim() : '';
    }

    function message(list, text) {
        list.replaceChildren();
        const div = document.createElement('div');
        div.className = 'op-empty';
        div.textContent = text;
        list.appendChild(div);
    }

    function render(card, slug, data) {
        const list = card.querySelector('[data-plugin-list]');
        const badge = card.querySelector('[data-plugin-count]');
        if (!list) return;
        const items = Array.isArray(data.items) ? data.items.slice(0, 10) : [];
        const count = Math.max(Number(data.count) || 0, items.length);
        if (badge) {
            badge.textContent = count > 999 ? '999+' : String(count);
            badge.classList.toggle('op-hidden', count === 0);
        }
        if (!items.length) {
            message(list, templateText(card, 'empty'));
            return;
        }
        list.replaceChildren();
        items.forEach(function (it) {
            const row = document.createElement('a');
            row.className = 'op-fav op-plugin-item';
            row.href = safeHref(slug, it && it.href);
            const text = document.createElement('div');
            text.className = 'op-fav-text';
            const title = document.createElement('div');
            title.className = 'op-fav-name';
            title.textContent = String((it && it.title) || '');
            const sub = document.createElement('div');
            sub.className = 'op-fav-sub';
            sub.textContent = String((it && it.subtitle) || '');
            text.appendChild(title);
            text.appendChild(sub);
            row.appendChild(text);
            if (it && it.badge) {
                const b = document.createElement('span');
                b.className = 'badge badge-secondary';
                b.textContent = String(it.badge);
                row.appendChild(b);
            }
            list.appendChild(row);
        });
    }

    function load(card, delay) {
        const slug = String(card.dataset.pluginSlug || '');
        const url = String(card.dataset.summaryUrl || '');
        if (!/^[a-z0-9][a-z0-9-]{1,48}$/.test(slug) || url !== '/apps/' + slug + '?summary=1') return;
        const next = function (ms) {
            clearTimeout(timers.get(card));
            timers.set(card, setTimeout(function () { load(card, ms); }, ms));
        };
        if (!document.body.contains(card)) { timers.delete(card); return; } // SPA navigated away
        if (document.hidden) { next(REFRESH_MS); return; }
        fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' })
            .then(function (r) { return r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status)); })
            .then(function (data) {
                if (!data || data.success !== true) throw new Error('bad answer');
                render(card, slug, data);
                next(REFRESH_MS);
            })
            .catch(function () {
                const list = card.querySelector('[data-plugin-list]');
                if (list) message(list, templateText(card, 'error'));
                next(Math.min(MAX_BACKOFF_MS, Math.max(REFRESH_MS, (delay || REFRESH_MS) * 2)));
            });
    }

    function init() {
        document.querySelectorAll('[data-plugin-card]').forEach(function (card) { load(card, REFRESH_MS); });
    }

    window.PluginSummaryCards = { init: init, safeHref: safeHref, render: render };
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
})();
