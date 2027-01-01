/* Page script of templates/views/login/index.php */

async function loginWithPasskey() {
    if (!window.PublicKeyCredential) {
        if (window.notify) {
            window.notify.warning(__('js.login.passkey_unsupported'));
        } else {
            alert(__('js.login.passkey_unsupported'));
        }
        return;
    }

    const pk = window.PasskeyCommon;
    const btn = document.getElementById('btnPasskeyLogin');
    const origHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> ' + __('js.login.verifying') + '';

    try {
        const optRes = await fetch('/api/passkey.php?action=auth-options');
        const optData = await optRes.json();
        if (!optData.success) {
            throw new Error(optData.error || __('js.login.passkey_options_failed'));
        }

        const getArgs = optData.options;
        getArgs.challenge = pk.base64urlToUint8Array(getArgs.challenge);

        if (getArgs.allowCredentials && Array.isArray(getArgs.allowCredentials) && getArgs.allowCredentials.length > 0) {
            getArgs.allowCredentials.forEach(c => {
                c.id = pk.base64urlToUint8Array(c.id);
            });
        }

        // With an IP address, rpId does not count as a domain under the W3C
        // standard; rpId is removed so the browser does not fail and the origin is used by default.
        if (pk.isIpv4Host(getArgs.rpId)) {
            delete getArgs.rpId;
        }

        const assertion = await navigator.credentials.get({ publicKey: getArgs });
        if (!assertion) {
            throw new Error(__('js.login.passkey_cancelled'));
        }

        const payload = {
            action: 'auth-verify',
            id: (assertion.rawId ? pk.arrayBufferToBase64(assertion.rawId) : '') || assertion.id,
            rawId: assertion.id,
            clientDataJSON: pk.arrayBufferToBase64(assertion.response.clientDataJSON),
            authenticatorData: pk.arrayBufferToBase64(assertion.response.authenticatorData),
            signature: pk.arrayBufferToBase64(assertion.response.signature),
        };

        const verifyData = await pk.postJson(payload);

        if (verifyData.success) {
            try {
                if (window.notify) window.notify.success(__('js.login.passkey_ok'));
            } catch (e) {
                console.warn(e);
            }
            const dest = (typeof window.safeSameOriginUrl === 'function')
                ? window.safeSameOriginUrl(verifyData.redirect, '/dashboard')
                : '/dashboard';
            window.location.href = dest;
        } else {
            throw new Error(verifyData.error || __('js.login.passkey_not_verified'));
        }
    } catch (err) {
        console.error(err);
        try {
            if (window.notify) {
                window.notify.error(err.message || __('js.login.passkey_failed'));
            } else {
                alert(err.message || __('js.login.passkey_failed'));
            }
        } catch (e) {
            alert(err.message || __('js.login.passkey_failed'));
        }
    } finally {
        btn.disabled = false;
        btn.innerHTML = origHtml;
    }
}
