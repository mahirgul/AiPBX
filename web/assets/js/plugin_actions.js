/**
 * Plugin actions on core pages: small buttons that open a plugin's own user page (/apps/<slug>)
 * with some data in the query string, e.g. "Open ticket" on a chat message.
 *
 * Shared by the chat page (chat_render.js) and the operator panel (operator_panel.js: mini chat and
 * call in progress; agent_ui.js: recent calls). The lists of actions come from the server
 * (PluginManager::chatMessageActions(), PluginManager::callActions()); this file keeps
 * only entries whose address is exactly /apps/<slug>, escapes label and icon, and builds the
 * address with URLSearchParams. No plugin code runs on these pages, and the data only ever goes
 * into a URL, never into HTML.
 */
(function () {
    'use strict';

    const SLUG_RE = /^[a-z0-9][a-z0-9_-]{0,63}$/;
    const ICON_RE = /^[a-zA-Z0-9 _-]{1,120}$/;
    const MAX_ACTIONS = 10;
    const URL_MAX = 6000; // well under the 8 KB request line web servers accept
    const TITLE_MAX = 120;
    const TEXT_MAX = 2000;
    const AUTHOR_MAX = 120;


    /** Only server-shaped actions: a plain slug and href === /apps/<slug>. */
    function list(raw) {
        return (Array.isArray(raw) ? raw : []).filter(function (a) {
            return a && typeof a.slug === 'string' && SLUG_RE.test(a.slug) && a.href === '/apps/' + a.slug;
        }).slice(0, MAX_ACTIONS);
    }

    /** One <button> per action; data-plugin-action is the index in list(), data-item-id the item. */
    function buttonsHtml(actions, className, itemId, fallbackIcon) {
        return actions.map(function (a, i) {
            const label = escapeHtml(Array.from(String(a.label || a.slug)).slice(0, 60).join(''));
            const icon = ICON_RE.test(String(a.icon || '')) ? a.icon : fallbackIcon;
            return `<button type="button" class="${escapeHtml(className)}" data-plugin-action="${i}" data-item-id="${escapeHtml(itemId)}" data-tip="${label}" aria-label="${label}"><i class="${escapeHtml(icon)}"></i></button>`;
        }).join('');
    }

    /** At most max characters (whole code points, so an emoji is never cut in half). */
    function clip(text, max) {
        const chars = Array.from(String(text == null ? '' : text));
        if (max <= 0) return '';
        return chars.length > max ? chars.slice(0, max - 1).join('') + '…' : chars.join('');
    }

    /** One line without control characters, at most max characters. */
    function oneLine(text, max) {
        return clip(String(text == null ? '' : text).replace(/[\u0000-\u001F\u007F]+/g, ' ').replace(/\s+/g, ' ').trim(), max);
    }

    /**
     * href + '?' + the non-empty fields, in order. The field named shrinkKey is shortened until the
     * address is at most URL_MAX characters (non-Latin text grows a lot when percent-encoded).
     */
    function buildUrl(href, fields, shrinkKey) {
        const vals = Object.assign({}, fields);
        const build = function () {
            const q = new URLSearchParams();
            Object.keys(vals).forEach(function (k) {
                const v = vals[k] == null ? '' : String(vals[k]);
                if (v !== '') q.set(k, v);
            });
            const qs = q.toString();
            return qs ? href + '?' + qs : href;
        };
        let url = build();
        while (url.length > URL_MAX && shrinkKey && vals[shrinkKey]) {
            const len = Array.from(String(vals[shrinkKey])).length;
            const next = clip(vals[shrinkKey], Math.floor(len * 0.8));
            vals[shrinkKey] = Array.from(next).length < len ? next : '';
            url = build();
        }
        return url;
    }

    // ------------------------------------------------------------ chat message actions

    function chatActions() {
        return list(window.CHAT_MESSAGE_ACTIONS);
    }

    /** Buttons for one chat message; none for deleted, system or unsaved messages. */
    function chatMessageButtons(msg, className) {
        if (!msg || msg.is_deleted || !msg.id || msg.msg_type === 'system') return '';
        return buttonsHtml(chatActions(), className, Number(msg.id), 'fas fa-share-square');
    }

    /**
     * /apps/<slug>?title=…&description=…&source=chat&reference=chat-msg-<id>[&author=<name> (<ext>)]:
     * the first line as title, the text (and file name) as description, the author when it is not myExt.
     */
    function chatMessageUrl(action, msg, myExt) {
        const body = String(msg.message || '').trim();
        const fileName = msg.msg_type === 'file' || msg.msg_type === 'image' ? String(msg.file_name || '').trim() : '';
        const firstLine = body.split(/\r?\n/).find(function (l) { return l.trim() !== ''; }) || fileName || '';
        const isMe = !!msg.is_me || (myExt != null && myExt !== '' && String(msg.sender_ext || '') === String(myExt));
        return buildUrl(action.href, {
            title: oneLine(firstLine, TITLE_MAX),
            description: clip([body, fileName && fileName !== body ? fileName : ''].filter(Boolean).join('\n'), TEXT_MAX),
            source: 'chat',
            reference: 'chat-msg-' + Number(msg.id),
            author: isMe ? '' : oneLine(`${msg.sender_name || ''} (${msg.sender_ext || ''})`, AUTHOR_MAX),
        }, 'description');
    }

    /** The address for a clicked chat action button, or '' when the button or message is not valid. */
    function chatActionTarget(btn, msg, myExt) {
        const action = chatActions()[Number(btn && btn.getAttribute ? btn.getAttribute('data-plugin-action') : NaN)];
        if (!action || !msg || msg.is_deleted || !msg.id || msg.msg_type === 'system') return '';
        return chatMessageUrl(action, msg, myExt);
    }

    /** Open a plugin user page via SPA when available so active WebRTC calls stay connected. */
    function navigate(url) {
        if (!url) return;
        if (typeof window.loadSPAPage === 'function') {
            window.loadSPAPage(url, true);
        } else {
            window.location.assign(url);
        }
    }

    // ------------------------------------------------------------ call actions

    const NUMBER_RE = /^[0-9A-Za-z+*#._@:-]{1,64}$/;
    const CALL_ID_RE = /^[A-Za-z0-9._:-]{1,64}$/;
    const DATETIME_RE = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/;

    function callActions() {
        return list(window.CALL_ACTIONS);
    }

    /** Buttons for one call (itemId: the call's row id, or 'live' for the call in progress). */
    function callButtons(call, className, itemId) {
        if (!call || !NUMBER_RE.test(String(call.number || '').trim())) return '';
        return buttonsHtml(callActions(), className, itemId, 'fas fa-share-square');
    }

    /**
     * /apps/<slug>?source=call&reference=call-<id>&number=…&name=…&direction=in|out&queue=…&started_at=…&duration=…&call_id=…
     * number/name are the other party; values that do not look right are left out.
     */
    function callUrl(action, call) {
        const number = String(call.number || '').trim();
        const callId = String(call.call_id || '').trim();
        const liveId = String(call.live_id || '').replace(/[^0-9]/g, '').slice(0, 16);
        const startedAt = String(call.started_at || '').trim();
        const duration = Number(call.duration);
        let reference = '';
        if (CALL_ID_RE.test(callId)) reference = 'call-' + callId;
        else if (liveId !== '') reference = 'call-live-' + liveId;
        return buildUrl(action.href, {
            source: 'call',
            reference: reference,
            number: NUMBER_RE.test(number) ? number : '',
            name: oneLine(call.name, 120),
            direction: call.direction === 'out' ? 'out' : (call.direction === 'in' ? 'in' : ''),
            queue: oneLine(call.queue, 80),
            started_at: DATETIME_RE.test(startedAt) ? startedAt : '',
            duration: Number.isInteger(duration) && duration >= 0 && duration <= 86400 ? String(duration) : '',
            call_id: CALL_ID_RE.test(callId) ? callId : '',
        }, '');
    }

    /** The address for a clicked call action button, or '' when the button or call is not valid. */
    function callActionTarget(btn, call) {
        const action = callActions()[Number(btn && btn.getAttribute ? btn.getAttribute('data-plugin-action') : NaN)];
        if (!action || !call || !NUMBER_RE.test(String(call.number || '').trim())) return '';
        return callUrl(action, call);
    }

    /** Local "YYYY-MM-DD HH:MM" for a time in milliseconds (the web phone's call start). */
    function localDateTime(ms) {
        const d = new Date(Number(ms));
        if (!Number.isFinite(d.getTime())) return '';
        const p = n => String(n).padStart(2, '0');
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
    }

    window.PluginActions = {
        list: list,
        buttonsHtml: buttonsHtml,
        clip: clip,
        oneLine: oneLine,
        buildUrl: buildUrl,
        chatActions: chatActions,
        chatMessageButtons: chatMessageButtons,
        chatMessageUrl: chatMessageUrl,
        chatActionTarget: chatActionTarget,
        navigate: navigate,
        callActions: callActions,
        callButtons: callButtons,
        callUrl: callUrl,
        callActionTarget: callActionTarget,
        localDateTime: localDateTime,
    };
})();
