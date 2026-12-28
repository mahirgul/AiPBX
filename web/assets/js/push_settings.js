/* Page script of templates/views/push_settings/index.php */

function togglePushFields() {
    var providerEl = document.getElementById('pushProviderSelect');
    var provider = providerEl ? providerEl.value : 'none';
    var fcmSection = document.getElementById('fcmConfigSection');
    if (fcmSection) {
        fcmSection.style.display = (provider === 'fcm') ? 'block' : 'none';
    }
    var apnsModeEl = document.getElementById('pushApnsModeSelect');
    var apnsMode = apnsModeEl ? apnsModeEl.value : 'none';
    var apnsSection = document.getElementById('apnsConfigSection');
    if (apnsSection) {
        apnsSection.style.display = (apnsMode === 'direct') ? 'block' : 'none';
    }
    var relaySection = document.getElementById('relayConfigSection');
    if (relaySection) {
        relaySection.style.display = (provider === 'relay' || apnsMode === 'relay') ? 'block' : 'none';
    }
}

function sendTestPush() {
    var select = document.getElementById('testTargetSelect');
    var target = select.value;
    var resultBox = document.getElementById('testResultBox');
    var btn = document.getElementById('btnTestPush');

    if (!target) {
        alert(__('js.push.select_target'));
        return;
    }

    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> ' + __('js.common.sending') + '';
    resultBox.style.display = 'none';

    var formData = new FormData();
    formData.append('csrf_token', window.CSRF_TOKEN);
    formData.append('target', target);
    formData.append('type', 'extension');

    fetch('/push-settings?action=test_push', {
        method: 'POST',
        body: formData
    })
    .then(function(res) { return res.json(); })
    .then(function(data) {
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-paper-plane"></i> ' + __('js.push.send_test') + '';
        resultBox.style.display = 'block';
        if (data.success) {
            resultBox.innerHTML = '<div class="alert alert-success"><i class="fas fa-check-circle"></i> ' + escapeHtml(data.message || __('js.common.success')) + '</div>';
        } else {
            resultBox.innerHTML = '<div class="alert alert-danger"><i class="fas fa-exclamation-triangle"></i> ' + escapeHtml(data.message || __('js.push.send_failed')) + '</div>';
        }
    })
    .catch(function(err) {
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-paper-plane"></i> ' + __('js.push.send_test') + '';
        resultBox.style.display = 'block';
        resultBox.innerHTML = '<div class="alert alert-danger"><i class="fas fa-times-circle"></i> ' + escapeHtml(__('js.common.request_failed_colon') + String(err || '')) + '</div>';
    });
}

(function () {
    var section = document.getElementById('fcmConfigSection');
    if (!section) return;

    function showImportNotice(level, msg) {
        var box = document.getElementById('fcmJsonImportNotice');
        if (box) {
            box.replaceChildren();
            var alertDiv = document.createElement('div');
            alertDiv.className = 'alert alert-' + level + ' u-mb-0';
            alertDiv.textContent = msg;
            box.appendChild(alertDiv);
            box.hidden = false;
        }
        if (window.showFooterToast) {
            window.showFooterToast(msg, level === 'danger' ? 'error' : (level === 'warning' ? 'warning' : 'success'));
        }
    }

    function setField(name, value) {
        if (!value) return;
        var el = section.querySelector('[name="' + name + '"]');
        if (el) el.value = value;
    }

    function pickAndroidClient(clients) {
        var ciMatch = null;
        for (var i = 0; i < clients.length; i++) {
            var c = clients[i];
            if (!c || typeof c !== 'object') continue;
            var pkg = c.client_info && c.client_info.android_client_info ? String(c.client_info.android_client_info.package_name || '') : '';
            if (pkg === 'com.mhrgl.AiPBX') return c;
            if (!ciMatch && pkg.toLowerCase() === 'com.mhrgl.aipbx') ciMatch = c;
        }
        return ciMatch || clients.find(function (c) { return c && typeof c === 'object'; }) || null;
    }

    function extractApiKey(client) {
        var list = Array.isArray(client && client.api_key) ? client.api_key : [];
        for (var i = 0; i < list.length; i++) {
            var k = list[i] && list[i].current_key ? String(list[i].current_key).trim() : '';
            if (k) return k;
        }
        return '';
    }

    function applyFirebaseJson(rawText) {
        var parsed;
        try {
            parsed = JSON.parse(rawText);
        } catch (e) {
            showImportNotice('danger', section.dataset.textJsonInvalid || 'Invalid JSON file.');
            return;
        }
        if (!parsed || typeof parsed !== 'object') {
            showImportNotice('danger', section.dataset.textJsonInvalid || 'Invalid JSON file.');
            return;
        }

        // Case 1: Firebase Service Account JSON
        if (parsed.type === 'service_account' || (parsed.client_email && parsed.private_key)) {
            setField('push_fcm_service_account', rawText.trim());
            if (parsed.project_id) {
                setField('push_fcm_project_id', String(parsed.project_id).trim());
            }
            showImportNotice('success', section.dataset.textSaLoaded || 'Service Account JSON loaded.');
            return;
        }

        // Case 2: google-services.json
        if (parsed.project_info && Array.isArray(parsed.client)) {
            var selected = pickAndroidClient(parsed.client);
            var appId = selected && selected.client_info && selected.client_info.mobilesdk_app_id
                ? String(selected.client_info.mobilesdk_app_id).trim() : '';
            var apiKey = extractApiKey(selected);
            if (!appId || !apiKey) {
                showImportNotice('danger', section.dataset.textJsonInvalid || 'Invalid google-services.json.');
                return;
            }
            var projectId = String(parsed.project_info.project_id || '').trim();
            var senderId = String(parsed.project_info.project_number || '').trim();
            var pkgName = selected && selected.client_info && selected.client_info.android_client_info
                ? String(selected.client_info.android_client_info.package_name || '').trim() : '';

            setField('push_fcm_project_id', projectId);
            setField('push_fcm_sender_id', senderId);
            setField('push_fcm_app_id', appId);
            setField('push_fcm_api_key', apiKey);

            var warnEl = document.getElementById('fcmClientMissingWarn');
            if (warnEl) warnEl.hidden = true;

            if (pkgName && pkgName !== 'com.mhrgl.AiPBX') {
                var tpl = section.dataset.textGsPkgWarn || 'Loaded, but package name is %s instead of com.mhrgl.AiPBX.';
                showImportNotice('warning', tpl.replace('%s', pkgName));
            } else {
                showImportNotice('success', section.dataset.textGsLoaded || 'google-services.json parameters loaded.');
            }
            return;
        }

        showImportNotice('danger', section.dataset.textJsonInvalid || 'Unrecognized Firebase JSON file.');
    }

    function wireJsonButton(btnId, inputId) {
        var btn = document.getElementById(btnId);
        var input = document.getElementById(inputId);
        if (!btn || !input) return;
        btn.addEventListener('click', function () {
            input.value = '';
            input.click();
        });
        input.addEventListener('change', function () {
            var files = input.files ? Array.prototype.slice.call(input.files) : [];
            if (!files.length) return;
            files.forEach(function (file) {
                var reader = new FileReader();
                reader.onload = function (ev) {
                    applyFirebaseJson(String((ev && ev.target && ev.target.result) || ''));
                };
                reader.readAsText(file);
            });
        });
    }

    wireJsonButton('btnLoadFcmJson', 'fcmJsonFile');
})();
