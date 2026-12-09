/**
 * Directory Sync page interactions (Entra ID & LDAP/AD).
 */
(function () {
    const cfg = window.DIRECTORY_SYNC || {};
    const formBox = document.getElementById('dirSourceFormBox');
    const form = document.getElementById('dirSourceForm');
    if (!formBox || !form) return;

    const providerSelect = document.getElementById('dir_provider');
    const entraFields = document.getElementById('dirEntraFields');
    const ldapFields = document.getElementById('dirLdapFields');
    const schemeSelect = document.getElementById('dir_ldap_scheme');
    const portInput = document.getElementById('dir_ldap_port');

    function toggleProviderFields() {
        const isLdap = providerSelect.value === 'ldap';
        entraFields.style.display = isLdap ? 'none' : 'block';
        ldapFields.style.display = isLdap ? 'block' : 'none';
    }

    function updateLdapPort() {
        if (schemeSelect.value === 'ldap' && portInput.value === '636') {
            portInput.value = '389';
        } else if (schemeSelect.value === 'ldaps' && portInput.value === '389') {
            portInput.value = '636';
        }
    }

    function formatGroupRoleMap(map) {
        if (!map || typeof map !== 'object') return '';
        return Object.entries(map).map(([k, v]) => k + '=' + v).join('\n');
    }

    function openNewForm() {
        document.getElementById('dirFormTitle').innerHTML = '<i class="fas fa-plus"></i> ' + escapeHtml(cfg.newLabel || '');
        form.reset();
        document.getElementById('dir_id').value = '';
        document.getElementById('dir_provider').value = 'entra';
        document.getElementById('dir_extension_attribute').value = 'businessPhones';
        document.getElementById('dir_ldap_scheme').value = 'ldaps';
        document.getElementById('dir_ldap_port').value = '636';
        document.getElementById('dir_user_filter').value = '(&(objectCategory=person)(objectClass=user))';
        document.getElementById('dir_username_attr').value = 'sAMAccountName';
        document.getElementById('dir_email_attr').value = 'mail';
        document.getElementById('dir_name_attr').value = 'displayName';
        document.getElementById('dir_extension_attr').value = 'ipPhone';
        document.getElementById('dir_use_starttls').checked = true;
        document.getElementById('dir_verify_tls').checked = true;
        document.getElementById('dir_deactivate_missing').checked = true;
        document.getElementById('dir_is_active').checked = true;
        document.getElementById('dir_interval').value = '60';
        document.getElementById('dirTestFeedback').textContent = '';
        toggleProviderFields();
        formBox.style.display = 'block';
        formBox.scrollIntoView({ behavior: 'smooth' });
    }

    function openEditForm(s) {
        const c = s.config || {};
        document.getElementById('dirFormTitle').innerHTML = '<i class="fas fa-pencil-alt"></i> ' + escapeHtml(cfg.editLabel || '') + ': ' + escapeHtml(s.name || '');
        form.reset();
        document.getElementById('dir_id').value = s.id || '';
        document.getElementById('dir_name').value = s.name || '';
        document.getElementById('dir_provider').value = s.provider || 'entra';
        document.getElementById('dir_secret').value = '';
        document.getElementById('dir_default_role').value = s.default_role || 'user';
        document.getElementById('dir_interval').value = s.interval_minutes || 60;
        document.getElementById('dir_sync_extensions').checked = Number(s.sync_extensions) === 1;
        document.getElementById('dir_deactivate_missing').checked = Number(s.deactivate_missing) === 1;
        document.getElementById('dir_is_active').checked = Number(s.is_active) === 1;
        document.getElementById('dir_group_role_map').value = formatGroupRoleMap(c.group_role_map);

        if (s.provider === 'ldap') {
            document.getElementById('dir_ldap_scheme').value = c.scheme || 'ldaps';
            document.getElementById('dir_ldap_host').value = c.host || '';
            document.getElementById('dir_ldap_port').value = c.port || (c.scheme === 'ldap' ? 389 : 636);
            document.getElementById('dir_bind_dn').value = c.bind_dn || '';
            document.getElementById('dir_base_dn').value = c.base_dn || '';
            document.getElementById('dir_user_filter').value = c.user_filter || '(&(objectCategory=person)(objectClass=user))';
            document.getElementById('dir_username_attr').value = c.username_attr || 'sAMAccountName';
            document.getElementById('dir_email_attr').value = c.email_attr || 'mail';
            document.getElementById('dir_name_attr').value = c.name_attr || 'displayName';
            document.getElementById('dir_extension_attr').value = c.extension_attr || 'ipPhone';
            document.getElementById('dir_use_starttls').checked = Boolean(c.use_starttls);
            document.getElementById('dir_verify_tls').checked = c.verify_tls !== false;
        } else {
            document.getElementById('dir_tenant_id').value = c.tenant_id || '';
            document.getElementById('dir_client_id').value = c.client_id || '';
            document.getElementById('dir_extension_attribute').value = c.extension_attribute || 'businessPhones';
        }
        document.getElementById('dirTestFeedback').textContent = '';
        toggleProviderFields();
        formBox.style.display = 'block';
        formBox.scrollIntoView({ behavior: 'smooth' });
    }

    function testConnection() {
        const fb = document.getElementById('dirTestFeedback');
        fb.innerHTML = '<i class="fas fa-spinner fa-spin"></i> ' + __('js.directory_sync.testing');
        const body = new URLSearchParams(new FormData(form));
        body.set('action', 'test_source');
        body.set('csrf_token', cfg.csrf || '');

        fetch('/directory-sync', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
            body: body.toString()
        })
            .then(r => r.json())
            .then(res => {
                if (res.ok) {
                    fb.innerHTML = '<span class="text-success"><i class="fas fa-check-circle"></i> ' + escapeHtml(res.message || '') + '</span>';
                } else {
                    fb.innerHTML = '<span class="text-danger"><i class="fas fa-times-circle"></i> ' + escapeHtml(res.message || '') + '</span>';
                }
            })
            .catch(err => {
                fb.innerHTML = '<span class="text-danger"><i class="fas fa-exclamation-triangle"></i> ' + escapeHtml(err.message || '') + '</span>';
            });
    }

    let pendingApplySourceId = null;

    function runSync(sourceId, sourceName, dryRun) {
        const title = document.getElementById('dirPreviewTitle');
        const status = document.getElementById('dirPreviewStatus');
        const counts = document.getElementById('dirPreviewCounts');
        const details = document.getElementById('dirPreviewDetails');
        const applyBtn = document.getElementById('dirApplyFromPreviewBtn');

        pendingApplySourceId = dryRun ? sourceId : null;
        applyBtn.style.display = 'none';
        title.innerHTML = '<i class="fas fa-sitemap"></i> ' + escapeHtml(dryRun ? (cfg.previewTitle || '') : (cfg.syncTitle || '')) + ': ' + escapeHtml(sourceName || '');
        status.innerHTML = '<span class="badge badge-info"><i class="fas fa-spinner fa-spin"></i> ' + __('js.directory_sync.running') + '</span>';
        counts.innerHTML = '';
        details.innerHTML = '';
        UIHelper.openOverlayModal('dirSyncPreviewModal');

        const body = new URLSearchParams();
        body.set('csrf_token', cfg.csrf || '');
        body.set('action', 'run_sync');
        body.set('id', String(sourceId));
        body.set('dry_run', dryRun ? '1' : '0');

        fetch('/directory-sync', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
            body: body.toString()
        })
            .then(r => r.json())
            .then(res => {
                if (!res.ok) {
                    status.innerHTML = '<span class="badge badge-danger"><i class="fas fa-times"></i> ' + escapeHtml(res.error || __('js.directory_sync.failed')) + '</span>';
                    return;
                }
                const c = dryRun ? (res.counts || {}) : (res.summary || {});
                status.innerHTML = '<span class="badge badge-success"><i class="fas fa-check"></i> '
                    + escapeHtml(dryRun ? __('js.directory_sync.preview_ready') : __('js.directory_sync.sync_done')) + '</span>';

                const badges = dryRun
                    ? [
                        ['badge-info', __('js.directory_sync.upstream'), c.upstream || 0],
                        ['badge-success', __('js.directory_sync.create'), c.create || 0],
                        ['badge-primary', __('js.directory_sync.update'), c.update || 0],
                        ['badge-warning', __('js.directory_sync.deactivate'), c.deactivate || 0],
                        ['badge-secondary', __('js.directory_sync.unchanged'), c.unchanged || 0],
                        ['badge-danger', __('js.directory_sync.warnings'), c.warnings || 0],
                    ]
                    : [
                        ['badge-success', __('js.directory_sync.create'), c.created || 0],
                        ['badge-primary', __('js.directory_sync.update'), c.updated || 0],
                        ['badge-warning', __('js.directory_sync.deactivate'), c.deactivated || 0],
                        ['badge-secondary', __('js.directory_sync.unchanged'), c.unchanged || 0],
                        ['badge-danger', __('js.directory_sync.warnings'), c.warnings || 0],
                    ];
                counts.innerHTML = badges.map(([cls, label, val]) =>
                    '<span class="badge ' + cls + '">' + escapeHtml(label) + ': ' + escapeHtml(String(val)) + '</span>'
                ).join('');

                if (dryRun && res.plan) {
                    const sections = [];
                    const listUsers = (titleText, items) => {
                        if (!items || !items.length) return;
                        sections.push('<div class="u-mb-10"><strong>' + escapeHtml(titleText) + ' (' + items.length + ')</strong><ul class="u-mt-4 u-mb-0">'
                            + items.slice(0, 50).map(u => '<li><code>' + escapeHtml(u.username || u.external_id || '') + '</code>'
                                + (u.role ? ' [' + escapeHtml(u.role) + ']' : '')
                                + (u.extension ? ' · ext ' + escapeHtml(u.extension) : '')
                                + (u.code ? ' · ' + escapeHtml(u.code) : '')
                                + '</li>').join('')
                            + '</ul></div>');
                    };
                    listUsers(__('js.directory_sync.create'), res.plan.create);
                    listUsers(__('js.directory_sync.update'), res.plan.update);
                    listUsers(__('js.directory_sync.deactivate'), res.plan.deactivate);
                    listUsers(__('js.directory_sync.warnings'), res.plan.warnings);
                    details.innerHTML = sections.join('') || '<p class="text-muted">' + escapeHtml(__('js.directory_sync.no_changes')) + '</p>';
                    applyBtn.style.display = 'inline-flex';
                } else {
                    const warnList = (res.warnings || []).map(w =>
                        '<li><code>' + escapeHtml(w.username || w.external_id || '') + '</code>: ' + escapeHtml(w.code || w.detail || '') + '</li>'
                    ).join('');
                    details.innerHTML = warnList ? '<ul class="u-mt-4">' + warnList + '</ul>' : '';
                    setTimeout(() => location.reload(), 1200);
                }
            })
            .catch(err => {
                status.innerHTML = '<span class="badge badge-danger">' + escapeHtml(err.message || '') + '</span>';
            });
    }

    document.getElementById('dirNewSourceBtn')?.addEventListener('click', openNewForm);
    document.getElementById('dirCancelFormBtn')?.addEventListener('click', () => { formBox.style.display = 'none'; });
    document.getElementById('dirTestBtn')?.addEventListener('click', testConnection);
    providerSelect.addEventListener('change', toggleProviderFields);
    schemeSelect.addEventListener('change', updateLdapPort);

    document.querySelectorAll('.dir-edit-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            try {
                openEditForm(JSON.parse(btn.getAttribute('data-source') || '{}'));
            } catch (e) {}
        });
    });

    document.querySelectorAll('.dir-dry-run-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            runSync(Number(btn.getAttribute('data-id')), btn.getAttribute('data-name') || '', true);
        });
    });

    document.querySelectorAll('.dir-sync-now-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            if (!confirm(__('js.directory_sync.confirm_sync'))) return;
            runSync(Number(btn.getAttribute('data-id')), btn.getAttribute('data-name') || '', false);
        });
    });

    document.getElementById('dirApplyFromPreviewBtn')?.addEventListener('click', () => {
        if (pendingApplySourceId) {
            runSync(pendingApplySourceId, '', false);
        }
    });
})();
