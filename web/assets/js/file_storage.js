/* Page script of templates/views/file_storage/index.php */

// Shows the bucket fields only when "S3-compatible storage" is selected and handles SFTP secret-clear checkboxes.
(function () {
    const form = document.getElementById('storageForm');
    if (form) {
        const update = () => {
            const checked = form.querySelector('input.storage-backend:checked');
            const s3 = checked !== null && checked.value === 's3';
            form.querySelectorAll('.storage-s3').forEach(el => { el.style.display = s3 ? '' : 'none'; });
        };
        form.querySelectorAll('input.storage-backend').forEach(r => r.addEventListener('change', update));
        update();
    }

    const bindClear = (checkboxId, inputId) => {
        const cb = document.getElementById(checkboxId);
        const input = document.getElementById(inputId);
        if (!cb || !input) return;
        const sync = () => {
            if (cb.checked) {
                input.value = '';
            }
            input.disabled = cb.checked;
        };
        cb.addEventListener('change', sync);
        sync();
    };
    bindClear('sftpClearPassword', 'archiveSftpPassword');
    bindClear('sftpClearKey', 'archiveSftpKey');
})();
