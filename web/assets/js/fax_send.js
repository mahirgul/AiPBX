/**
 * Fax send - "Upload PDF" / "Write text" tab switching + WYSIWYG editor
 */
(function () {
    var editorEl = document.getElementById('fax-text-editor');
    var quill = null;

    if (editorEl && typeof Quill !== 'undefined') {
        // Font/size switch to a STYLE-based attributor instead of class-based
        // (ql-font-x) so the editor.root.innerHTML output is self-contained
        // (without depending on Quill's own CSS; TextFaxHelper/mPDF on the
        // server read the inline styles directly).
        var Font = Quill.import('attributors/style/font');
        Font.whitelist = ['dejavusans', 'dejavuserif', 'dejavusansmono'];
        Quill.register(Font, true);

        var Size = Quill.import('attributors/style/size');
        Size.whitelist = ['10px', '12px', '14px', '16px', '18px', '20px', '24px'];
        Quill.register(Size, true);

        var Align = Quill.import('attributors/style/align');
        Quill.register(Align, true);

        quill = new Quill('#fax-text-editor', {
            theme: 'snow',
            placeholder: editorEl.getAttribute('data-placeholder') || '',
            modules: { toolbar: '#fax-text-toolbar' },
            formats: ['font', 'size', 'bold', 'italic', 'underline', 'align', 'list']
        });
        quill.format('font', 'dejavusans');
        quill.format('size', '12px');
    }

    window.switchFaxComposeMode = function (mode) {
        var isText = mode === 'text';

        document.querySelectorAll('.fax-compose-tab-btn').forEach(function (btn) {
            btn.classList.toggle('active', btn.getAttribute('data-mode') === mode);
        });

        var pdfPanel = document.getElementById('fax-compose-pdf');
        var textPanel = document.getElementById('fax-compose-text');
        if (pdfPanel) pdfPanel.style.display = isText ? 'none' : '';
        if (textPanel) textPanel.style.display = isText ? '' : 'none';

        var modeInput = document.getElementById('fax_compose_mode_input');
        if (modeInput) modeInput.value = mode;
    };

    var senderSelect = document.getElementById('fax_sender_did');
    var coverPanel = document.getElementById('fax-cover-panel');
    var coverCheckbox = document.getElementById('fax_cover_enabled');
    var coverFields = document.getElementById('fax-cover-fields');

    function syncCoverFieldsVisibility() {
        if (!coverFields) return;
        var active = !coverCheckbox || coverCheckbox.disabled || coverCheckbox.checked;
        coverFields.style.display = active ? '' : 'none';
    }

    function syncUnitCoverPanel() {
        if (!coverPanel) return;
        var map = window.FAX_UNIT_COVERS || {};
        var fallback = window.FAX_COVER_GLOBAL || { mode: 'off', template_id: 0 };
        var senderVal = senderSelect ? String(senderSelect.value || '').trim() : '';
        var policy = (senderVal && map[senderVal]) ? map[senderVal] : fallback;
        var mode = policy.mode || 'off';
        var tplId = parseInt(policy.template_id || 0, 10);

        coverPanel.style.display = mode === 'off' ? 'none' : '';
        var lbl = document.getElementById('fax_cover_enabled_label');
        var i18n = window.FAX_COVER_I18N || {};
        if (coverCheckbox) {
            coverCheckbox.disabled = mode === 'required';
            if (mode !== 'off') coverCheckbox.checked = true;
        }
        if (lbl) {
            lbl.textContent = mode === 'required' ? (i18n.required || lbl.textContent) : (i18n.optional || lbl.textContent);
        }
        var tplSelect = document.getElementById('fax_cover_template');
        if (tplSelect) {
            var target = tplId > 0 ? String(tplId) : '0';
            if (tplSelect.querySelector('option[value="' + target + '"]')) {
                tplSelect.value = target;
            }
        }
        syncCoverFieldsVisibility();
    }
    if (coverCheckbox) {
        coverCheckbox.addEventListener('change', syncCoverFieldsVisibility);
        syncCoverFieldsVisibility();
    }
    if (senderSelect && coverPanel) {
        senderSelect.addEventListener('change', syncUnitCoverPanel);
        syncUnitCoverPanel();
    }

    var form = document.getElementById('faxSendForm');
    if (form) {
        form.addEventListener('submit', function (e) {
            var modeInput = document.getElementById('fax_compose_mode_input');
            var mode = modeInput ? modeInput.value : 'pdf';
            var contentInput = document.getElementById('fax_text_content_input');
            if (contentInput && quill) {
                contentInput.value = quill.getText().trim() === '' ? '' : quill.root.innerHTML;
            }

            var isPreview = !!(e.submitter && e.submitter.name === 'cover_preview');
            var fileInput = document.getElementById('fax_pdf_file_input');
            var hasBody = mode === 'text'
                ? !!(quill && quill.getText().trim() !== '')
                : !!(fileInput && fileInput.files && fileInput.files.length > 0);

            if (isPreview) {
                var coverWanted = !!(coverPanel && coverPanel.style.display !== 'none'
                    && (!coverCheckbox || coverCheckbox.disabled || coverCheckbox.checked));
                if (!coverWanted && !hasBody) {
                    e.preventDefault();
                    var warnKey = mode === 'text' ? 'js.fax.enter_text' : 'js.fax.select_pdf';
                    if (typeof showFooterToast === 'function') {
                        showFooterToast(__(warnKey), 'warning');
                    } else {
                        alert(__(warnKey));
                    }
                }
                return;
            }

            if (mode === 'text') {
                if (!hasBody) {
                    e.preventDefault();
                    if (typeof showFooterToast === 'function') {
                        showFooterToast(__('js.fax.enter_text'), 'warning');
                    } else {
                        alert(__('js.fax.enter_text'));
                    }
                    return;
                }
            } else {
                if (!hasBody) {
                    e.preventDefault();
                    if (typeof showFooterToast === 'function') {
                        showFooterToast(__('js.fax.select_pdf'), 'warning');
                    } else {
                        alert(__('js.fax.select_pdf'));
                    }
                }
            }
        });
    }
})();
