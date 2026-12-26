/**
 * Plugin actions on core pages: small buttons that open a plugin's own user page (/apps/<slug>)
 * with some data in the query string, e.g. "Open ticket" on a chat message.
 *
 * Shared by the chat page (chat_render.js) and the operator panel's mini chat (operator_panel.js).
 * The list of actions comes from the server (PluginManager::chatMessageActions()); this file keeps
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
            return `<button type="button" class="${escapeHtml(className)}" data-plugin-action="${i}" data-item-id="${escapeHtml(itemId)}" title="${label}" aria-label="${label}"><i class="${escapeHtml(icon)}"></i></button>`;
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
    };
})();
