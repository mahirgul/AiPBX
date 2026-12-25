/* Page script of templates/views/certificates/index.php */

// Operations take up to a minute (Let's Encrypt validation, service reloads):
// confirm where needed, then lock the page so nothing is submitted twice.
(function () {
    document.querySelectorAll('form.cert-form').forEach(form => {
        if (form.dataset.certBound === '1') return;
        form.dataset.certBound = '1';
        let lastClicked = null;
        form.addEventListener('click', e => {
            const b = e.target.closest('button[type=submit]');
            if (b && b.form === form) lastClicked = b;
        });
        form.addEventListener('submit', e => {
            const activeSubmitter = e.submitter || lastClicked;
            const msg = (activeSubmitter && activeSubmitter.form === form && activeSubmitter.dataset.confirm) || form.dataset.confirm;
            if (msg && !confirm(msg)) { e.preventDefault(); return; }
            if (activeSubmitter && activeSubmitter.name) {
                // Disabled buttons are not submitted: carry the clicked action over.
                const h = document.createElement('input');
                h.type = 'hidden'; h.name = activeSubmitter.name; h.value = activeSubmitter.value;
                form.appendChild(h);
            }
            document.querySelectorAll('form.cert-form button').forEach(b => b.disabled = true);
            if (activeSubmitter) activeSubmitter.innerHTML = '<i class="fas fa-spinner fa-spin"></i> ' + escapeHtml(window.CERTIFICATES_WORKING || '');
        });
    });
})();
