/* Shared WebAuthn / Passkey binary & transport helpers (login.js, security.js). */
(function () {
    'use strict';

    function base64urlToUint8Array(base64url) {
        if (!base64url) return new Uint8Array(0);
        if (base64url instanceof Uint8Array) return base64url;
        if (base64url instanceof ArrayBuffer) return new Uint8Array(base64url);
        let str = String(base64url).trim();
        if (str.startsWith('=?BINARY?B?') && str.endsWith('?=')) {
            str = str.substring(11, str.length - 2);
        }
        let base64 = str.replace(/-/g, '+').replace(/_/g, '/');
        while (base64.length % 4) {
            base64 += '=';
        }
        const raw = window.atob(base64);
        const bytes = new Uint8Array(raw.length);
        for (let i = 0; i < raw.length; i++) {
            bytes[i] = raw.charCodeAt(i);
        }
        return bytes;
    }

    function arrayBufferToBase64(buffer) {
        if (!buffer) return '';
        if (typeof buffer === 'string') return buffer;
        let binary = '';
        const bytes = buffer instanceof Uint8Array ? buffer : new Uint8Array(buffer);
        for (let i = 0; i < bytes.byteLength; i++) {
            binary += String.fromCharCode(bytes[i]);
        }
        return window.btoa(binary);
    }

    function isIpv4Host(rpId) {
        return typeof rpId === 'string' && /^(?:[0-9]{1,3}\.){3}[0-9]{1,3}$/.test(rpId);
    }

    async function postJson(payload, csrfToken) {
        const headers = { 'Content-Type': 'application/json' };
        if (csrfToken) {
            headers['X-CSRF-Token'] = csrfToken;
        }
        const res = await fetch('/api/passkey.php', {
            method: 'POST',
            headers: headers,
            body: JSON.stringify(payload)
        });
        return res.json();
    }

    window.PasskeyCommon = {
        base64urlToUint8Array: base64urlToUint8Array,
        arrayBufferToBase64: arrayBufferToBase64,
        isIpv4Host: isIpv4Host,
        postJson: postJson
    };
    window.base64urlToUint8Array = base64urlToUint8Array;
    window.arrayBufferToBase64 = arrayBufferToBase64;
})();
