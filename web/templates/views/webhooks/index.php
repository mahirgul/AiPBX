<?php
/**
 * Admin -> Outbound Webhooks (`/webhooks`)
 *
 * @var list<array<string, mixed>> $webhooks
 * @var array<string, string> $supported_events
 * @var list<array<string, mixed>> $recent_deliveries
 * @var string $csrf_token
 */
?>

<div class="card u-mb-20">
    <?php echo uiPageHeaderOpen('fa-key', h(t('sidebar.item_api_hub', 'API & Connections')), 'webhooksHelpBox'); ?>
<?php echo uiPageHeaderActions(); ?>
<div class="u-flex-center u-gap-8">
            <form method="POST" class="u-d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                <input type="hidden" name="process_queue_now" value="1">
                <button type="submit" class="btn btn-secondary btn-sm">
                    <i class="fas fa-sync-alt"></i> <?php echo htmlspecialchars(t('webhooks.btn_flush_queue', 'Process Pending Queue Now')); ?>
                </button>
            </form>
            <button type="button" class="btn btn-primary btn-sm" onclick="openWebhookForm(null)">
                <i class="fas fa-plus-circle"></i> <?php echo htmlspecialchars(t('webhooks.btn_new', 'Add Webhook')); ?>
            </button>
        </div>
<?php echo uiPageHeaderClose(); ?>
<?php $apiActiveTab = 'webhooks'; require dirname(__DIR__) . '/api_keys/_api_tabs_bar.php'; ?>
<?php echo uiHelpBoxOpen('webhooksHelpBox', t('common.module_guide')); ?><?php echo t('webhooks.help_body'); ?><?php echo uiHelpBoxClose(); ?>

    <div id="createWebhookBox" class="ui-surface-drawer" style="display: none;">
        <form method="POST" id="webhookForm">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <input type="hidden" name="save_webhook" value="1">
            <input type="hidden" name="webhook_id" id="wh_id" value="0">
            <input type="hidden" name="is_active" id="wh_is_active" value="1">

            <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-220-1fr u-gap-16 u-mb-16">
                <div class="form-group">
                    <label class="form-label u-fw-600"><?php echo htmlspecialchars(t('webhooks.field_name', 'Webhook Name')); ?></label>
                    <input type="text" name="name" id="wh_name" class="form-control" placeholder="e.g. CRM Call Ended Hook" required>
                </div>
                <div class="form-group">
                    <label class="form-label u-fw-600"><?php echo htmlspecialchars(t('webhooks.field_url', 'Target URL (HTTPS/HTTP)')); ?></label>
                    <input type="url" name="target_url" id="wh_target_url" class="form-control" placeholder="https://crm.example.com/webhooks/aipbx" required>
                </div>
                <div class="form-group">
                    <label class="form-label u-fw-600"><?php echo htmlspecialchars(t('webhooks.field_secret', 'Signing Secret (HMAC-SHA256)')); ?></label>
                    <input type="text" name="secret" id="wh_secret" class="form-control" autocomplete="new-password" placeholder="Leave blank to auto-generate whsec_..." data-ph-create="Leave blank to auto-generate whsec_..." data-ph-edit="<?php echo htmlspecialchars(t('directory_sync.secret_keep', 'Leave empty to keep saved secret'), ENT_QUOTES); ?>">
                </div>
                <div class="form-group">
                    <label class="form-label u-fw-600"><?php echo htmlspecialchars(t('webhooks.field_retries', 'Max Retries')); ?></label>
                    <input type="number" name="max_retries" id="wh_max_retries" class="form-control" value="5" min="1" max="10">
                </div>
            </div>

            <div class="form-group u-mb-16">
                <label class="form-label u-fw-600 u-mb-8" style="display: block;">
                    <?php echo htmlspecialchars(t('webhooks.field_events', 'Subscribed Events')); ?>
                </label>
                <div class="u-d-grid u-gtc-repeat-auto-fit-minmax-260-1fr u-gap-8">
                    <?php foreach ($supported_events as $evKey => $evDesc): ?>
                        <label class="u-d-flex u-ai-center u-gap-8 u-p-8-12 u-bd-1-solid-border-color u-r-8 u-pointer u-fs-12">
                            <input type="checkbox" name="events[]" class="wh-event-cb" value="<?php echo htmlspecialchars($evKey); ?>">
                            <span><code><?php echo htmlspecialchars($evKey); ?></code> — <?php echo htmlspecialchars($evDesc); ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="u-d-flex u-jc-flex-end u-gap-8">
                <button type="button" class="btn btn-secondary" onclick="document.getElementById('createWebhookBox').style.display='none';">
                    <?php echo htmlspecialchars(t('common.cancel', 'Cancel')); ?>
                </button>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save"></i> <?php echo htmlspecialchars(t('common.save', 'Save')); ?>
                </button>
            </div>
        </form>
    </div>

    <?php echo uiTableOpen([
        htmlspecialchars(t('webhooks.col_name', 'Webhook & Target URL')),
        htmlspecialchars(t('webhooks.col_events', 'Subscribed Events')),
        htmlspecialchars(t('webhooks.col_secret', 'HMAC Secret')),
        htmlspecialchars(t('webhooks.col_last_delivery', 'Last Delivery')),
        ['label' => htmlspecialchars(t('common.actions', 'Actions')), 'class' => 'text-right'],
    ]); ?>
                <?php if (empty($webhooks)): ?>
                    <?php echo uiTableEmptyRow(5, t('webhooks.empty', 'No outbound webhooks configured yet.'), 'fa-bolt'); ?>
                <?php else: ?>
                    <?php foreach ($webhooks as $wh): ?>
                        <tr>
                            <td>
                                <strong><?php echo htmlspecialchars((string)$wh['name']); ?></strong>
                                <div class="text-muted u-fs-11"><code><?php echo htmlspecialchars((string)$wh['target_url']); ?></code></div>
                            </td>
                            <td>
                                <div class="u-d-flex u-wrap u-gap-4">
                                    <?php foreach ($wh['events'] as $ev): ?>
                                        <span class="badge badge-info u-fs-11"><?php echo htmlspecialchars((string)$ev); ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                            <td>
                                <code><?php echo htmlspecialchars((string)($wh['secret_masked'] ?: '—')); ?></code>
                            </td>
                            <td>
                                <?php if (!empty($wh['last_triggered_at'])): ?>
                                    <?php $okCode = (int)($wh['last_status_code'] ?? 0); ?>
                                    <?php echo uiBoolBadge($okCode >= 200 && $okCode < 300, 'HTTP ' . $okCode, null, '', 'danger'); ?>
                                    <span class="text-muted u-fs-11"><?php echo htmlspecialchars((string)$wh['last_triggered_at']); ?></span>
                                    <?php if (!empty($wh['last_error'])): ?>
                                        <div class="text-danger u-fs-11"><?php echo htmlspecialchars((string)$wh['last_error']); ?></div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="text-muted u-fs-12">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right">
<div class="table-actions-cell"><?php echo uiStatusToggleForm($wh['id'], $wh['is_active'] ?? 1, 'webhook_id'); ?>
                                <?php
                                $whEditData = [
                                    'id'          => (int)$wh['id'],
                                    'name'        => (string)$wh['name'],
                                    'target_url'  => (string)$wh['target_url'],
                                    'max_retries' => (int)($wh['max_retries'] ?? 5),
                                    'is_active'   => (int)($wh['is_active'] ?? 1),
                                    'events'      => array_values((array)($wh['events'] ?? [])),
                                ];
                                ?>
                                <form method="POST" class="u-d-inline">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                    <input type="hidden" name="test_webhook_id" value="<?php echo (int)$wh['id']; ?>">
                                    <button type="submit" class="btn btn-icon btn-compact-icon btn-secondary btn-sm" data-tip="<?php echo htmlspecialchars(t('webhooks.btn_test', 'Test'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('webhooks.btn_test', 'Test'), ENT_QUOTES); ?>">
                                        <i class="fas fa-paper-plane" aria-hidden="true"></i>
                                    </button>
                                </form>
                                <button type="button" class="btn btn-icon btn-compact-icon btn-secondary btn-sm" data-tip="<?php echo htmlspecialchars(t('common.edit', 'Edit'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('common.edit', 'Edit'), ENT_QUOTES); ?>" onclick="openWebhookForm(<?php echo htmlspecialchars((string)json_encode($whEditData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES); ?>)">
                                    <i class="fas fa-edit" aria-hidden="true"></i>
                                </button>
                                <form method="POST" class="u-d-inline" onsubmit="return confirm(<?php echo jsArg(t('webhooks.confirm_delete', 'Delete this webhook?')); ?>);">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                    <input type="hidden" name="delete_webhook_id" value="<?php echo (int)$wh['id']; ?>">
                                    <button type="submit" class="btn btn-icon btn-compact-icon btn-danger btn-sm" data-tip="<?php echo htmlspecialchars(t('common.delete', 'Delete'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('common.delete', 'Delete'), ENT_QUOTES); ?>">
                                        <i class="fas fa-trash-alt" aria-hidden="true"></i>
                                    </button>
                                </form></div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php echo uiTableClose(); ?>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title">
            <i class="fas fa-stream u-info"></i> <?php echo htmlspecialchars(t('webhooks.queue_title', 'Recent Event Delivery Queue')); ?>
        </div>
    </div>
    <?php echo uiTableOpen([
        htmlspecialchars(t('webhooks.col_event', 'Event')),
        htmlspecialchars(t('webhooks.col_target', 'Target')),
        htmlspecialchars(t('common.status', 'Status')),
        htmlspecialchars(t('webhooks.col_attempts', 'Attempts')),
        htmlspecialchars(t('webhooks.col_created', 'Queued At')),
    ]); ?>
                <?php if (empty($recent_deliveries)): ?>
                    <?php echo uiTableEmptyRow(5, t('webhooks.queue_empty', 'No recent event deliveries.'), 'fa-stream'); ?>
                <?php else: ?>
                    <?php foreach ($recent_deliveries as $q): ?>
                        <tr>
                            <td>
                                <code><?php echo htmlspecialchars((string)$q['event_name']); ?></code>
                                <div class="text-muted u-fs-11"><?php echo htmlspecialchars((string)$q['event_id']); ?></div>
                            </td>
                            <td>
                                <?php if (!empty($q['plugin_slug'])): ?>
                                    <span class="badge badge-info">plugin:<?php echo htmlspecialchars((string)$q['plugin_slug']); ?></span>
                                <?php else: ?>
                                    <strong><?php echo htmlspecialchars((string)($q['webhook_name'] ?? ('#' . $q['webhook_id']))); ?></strong>
                                    <div class="text-muted u-fs-11"><?php echo htmlspecialchars((string)($q['target_url'] ?? '')); ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php
                                $st = (string)$q['status'];
                                $badge = $st === 'delivered' ? 'badge-success' : ($st === 'failed' ? 'badge-danger' : 'badge-warning');
                                ?>
                                <span class="badge <?php echo $badge; ?>"><?php echo htmlspecialchars($st); ?></span>
                                <?php if (!empty($q['last_http_code'])): ?>
                                    <span class="badge badge-secondary u-fs-11">HTTP <?php echo (int)$q['last_http_code']; ?></span>
                                <?php endif; ?>
                                <?php if (!empty($q['last_error'])): ?>
                                    <div class="text-danger u-fs-11"><?php echo htmlspecialchars((string)$q['last_error']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?php echo (int)$q['attempts']; ?> / <?php echo (int)$q['max_attempts']; ?></td>
                            <td class="u-fs-12"><?php echo htmlspecialchars((string)$q['created_at']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php echo uiTableClose(); ?>
</div>

<script>
function openWebhookForm(wh) {
    var box = document.getElementById('createWebhookBox');
    if (!box) return;
    var idEl = document.getElementById('wh_id');
    var activeEl = document.getElementById('wh_is_active');
    var nameEl = document.getElementById('wh_name');
    var urlEl = document.getElementById('wh_target_url');
    var secretEl = document.getElementById('wh_secret');
    var retriesEl = document.getElementById('wh_max_retries');
    var cbs = box.querySelectorAll('.wh-event-cb');

    if (!wh) {
        if (box.style.display === 'block' && idEl && idEl.value === '0') {
            box.style.display = 'none';
            return;
        }
        if (idEl) idEl.value = '0';
        if (activeEl) activeEl.value = '1';
        if (nameEl) nameEl.value = '';
        if (urlEl) urlEl.value = '';
        if (secretEl) {
            secretEl.value = '';
            secretEl.placeholder = secretEl.getAttribute('data-ph-create') || '';
        }
        if (retriesEl) retriesEl.value = '5';
        cbs.forEach(function (cb) { cb.checked = false; });
    } else {
        if (idEl) idEl.value = String(wh.id || 0);
        if (activeEl) activeEl.value = String(wh.is_active ? 1 : 0);
        if (nameEl) nameEl.value = wh.name || '';
        if (urlEl) urlEl.value = wh.target_url || '';
        if (secretEl) {
            secretEl.value = '';
            secretEl.placeholder = secretEl.getAttribute('data-ph-edit') || '';
        }
        if (retriesEl) retriesEl.value = String(wh.max_retries || 5);
        var evs = Array.isArray(wh.events) ? wh.events : [];
        cbs.forEach(function (cb) { cb.checked = evs.indexOf(cb.value) !== -1; });
    }
    box.style.display = 'block';
    box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    if (nameEl) nameEl.focus();
}
</script>
