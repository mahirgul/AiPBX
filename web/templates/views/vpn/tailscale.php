<?php
/** Network → VPN, tab Tailscale. @var string $csrf @var array $ts @var ?string $tsLog @var string $tailnetHosts @var \Closure $size */
$expired = $ts['configured'] && $ts['state'] === 'NeedsLogin';
$expires = (int) $ts['key_expiry'];
$paths = [
    'direct' => ['success', t('vpn.ts_direct')],
    'relay' => ['warning', t('vpn.ts_relay')],
    'idle' => ['secondary', t('vpn.ts_idle')],
    'offline' => ['secondary', t('vpn.not_connected')],
];
?>
<p class="u-mt-0"><?php echo t('vpn.ts_intro'); ?></p>
<?php if ($ts['foreign']): ?>
    <div class="alert alert-warning"><i class="fas fa-triangle-exclamation"></i> <?php echo t('vpn.ts_foreign'); ?></div>
<?php elseif ($ts['installing']): ?>
    <div class="alert alert-info" id="tsInstalling"><i class="fas fa-spinner fa-spin"></i> <?php echo t('vpn.ts_installing'); ?></div>
<?php elseif (!$ts['installed']): ?>
    <?php if ($ts['install_error'] !== ''): ?>
        <div class="alert alert-danger"><i class="fas fa-exclamation-triangle"></i> <?php echo sprintf(t('vpn.ts_install_failed'), h($ts['install_error'])); ?></div>
    <?php endif; ?>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
        <input type="hidden" name="_tab" value="tailscale">
        <p class="u-muted u-fs-12"><?php echo t('vpn.ts_install_hint'); ?></p>
        <button type="submit" name="ts_install" value="1" class="btn btn-primary"><i class="fas fa-download"></i> <?php echo t('vpn.ts_install'); ?></button>
    </form>
<?php endif; ?>

<?php if ($ts['configured']): ?>
    <div class="u-d-flex u-ai-center u-gap-8 u-wrap u-mb-8">
        <strong><i class="fas fa-circle-nodes u-primary"></i> <?php echo h($ts['hostname']); ?></strong>
        <?php echo uiBoolBadge($ts['online'], t('vpn.connected'), $ts['enabled'] ? t('vpn.not_connected') : t('vpn.off'), 'u-fs-11', 'warning'); ?>
        <?php if ($ts['login_server'] !== ''): ?><span class="u-muted u-fs-12"><?php echo h($ts['login_server']); ?></span><?php endif; ?>
    </div>
    <?php if ($ts['address'] !== ''): ?>
        <p><?php echo sprintf(t('vpn.server_address'), '<code>' . h($ts['address']) . '</code>'); ?></p>
    <?php endif; ?>
    <?php if ($expired): ?>
        <div class="alert alert-danger"><i class="fas fa-exclamation-triangle"></i> <?php echo t('vpn.ts_expired'); ?></div>
    <?php elseif ($expires > 0 && $expires < time() + 30 * 86400): ?>
        <div class="alert alert-warning"><i class="fas fa-triangle-exclamation"></i> <?php echo sprintf(t('vpn.ts_expires'), h(date('Y-m-d H:i', $expires))); ?></div>
    <?php endif; ?>
    <?php foreach ($ts['health'] as $problem): ?>
        <p class="u-warning u-fs-12"><i class="fas fa-triangle-exclamation"></i> <?php echo h($problem); ?></p>
    <?php endforeach; ?>

    <form method="POST" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
        <input type="hidden" name="_tab" value="tailscale">
        <div class="form-group">
            <label class="u-check-label-6 u-mb-4" style="display: block;">
                <input type="hidden" name="ts_enabled" value="0">
                <input type="checkbox" name="ts_enabled" value="1" class="u-accent" <?php echo $ts['enabled'] ? 'checked' : ''; ?>>
                <?php echo t('vpn.enabled'); ?>
            </label>
            <label class="u-check-label-6" style="display: block;">
                <input type="hidden" name="ts_manage" value="0">
                <input type="checkbox" name="ts_manage" value="1" class="u-accent" <?php echo $ts['manage'] ? 'checked' : ''; ?>>
                <?php echo t('vpn.ts_manage'); ?>
            </label>
            <div class="u-muted u-fs-12"><?php echo t('vpn.ts_manage_hint'); ?></div>
        </div>
        <div class="form-group">
            <label class="form-label" for="ts_webhook_hosts"><?php echo t('vpn.ts_webhooks'); ?></label>
            <input type="text" name="ts_webhook_hosts" id="ts_webhook_hosts" class="form-control" value="<?php echo h(str_replace(',', ', ', $tailnetHosts)); ?>" placeholder="100.101.102.103">
            <div class="u-muted u-fs-12"><?php echo t('vpn.ts_webhooks_hint'); ?></div>
        </div>
        <button type="submit" name="ts_save" value="1" class="btn btn-primary btn-sm"><i class="fas fa-save"></i> <?php echo t('common.save'); ?></button>
        <a href="/vpn-client?tab=tailscale&amp;log=1#vpnLog" class="btn btn-secondary btn-sm"><i class="fas fa-scroll"></i> <?php echo t('vpn.show_log'); ?></a>
        <button type="submit" name="ts_logout" value="1" class="btn btn-danger btn-sm" onclick="return confirm(<?php echo jsArg(t('vpn.ts_confirm_logout')); ?>);"><i class="fas fa-right-from-bracket"></i> <?php echo t('vpn.ts_logout'); ?></button>
    </form>

    <?php if ($ts['peers'] !== []): ?>
        <h4 class="u-fs-13 u-fw-700 u-mt-16 u-mb-6"><?php echo t('vpn.devices'); ?></h4>
        <?php echo uiTableOpen([t('vpn.device_name'), t('vpn.address'), t('vpn.state'), t('vpn.traffic')]); ?>
            <?php foreach ($ts['peers'] as $peer): [$color, $label] = $paths[$peer['path']] ?? $paths['idle']; ?>
                <tr>
                    <td><?php echo h($peer['name']); ?></td>
                    <td><code><?php echo h($peer['ip']); ?></code></td>
                    <td><span class="badge badge-<?php echo $color; ?>"><?php echo h($label . ($peer['path'] === 'relay' ? ' (' . $peer['relay'] . ')' : '')); ?></span></td>
                    <td class="u-fs-12"><?php echo '↓ ' . $size((int) $peer['rx']) . ' · ↑ ' . $size((int) $peer['tx']); ?></td>
                </tr>
            <?php endforeach; ?>
        <?php echo uiTableClose(); ?>
        <p class="u-muted u-fs-12"><?php echo t('vpn.ts_relay_hint'); ?></p>
    <?php endif; ?>
<?php endif; ?>

<?php if ($ts['installed'] && !$ts['foreign'] && (!$ts['configured'] || $expired || $expires > 0)): ?>
    <?php if ($ts['configured']): ?><hr class="u-mt-16 u-mb-16"><?php endif; ?>
    <form method="POST" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?php echo h($csrf); ?>">
        <input type="hidden" name="_tab" value="tailscale">
        <?php if ($ts['configured']): ?>
            <input type="hidden" name="ts_hostname" value="<?php echo h($ts['hostname']); ?>">
            <input type="hidden" name="ts_server" value="<?php echo h($ts['login_server']); ?>">
            <input type="hidden" name="ts_manage" value="<?php echo $ts['manage'] ? '1' : ''; ?>">
        <?php endif; ?>
        <div class="form-group">
            <label class="form-label" for="ts_key"><?php echo t('vpn.ts_key'); ?></label>
            <input type="password" name="ts_key" id="ts_key" class="form-control" autocomplete="new-password" maxlength="256" required>
            <div class="u-muted u-fs-12"><?php echo t('vpn.ts_key_hint'); ?></div>
        </div>
        <?php if (!$ts['configured']): ?>
            <div class="u-grid-2 u-gap-12">
                <div class="form-group">
                    <label class="form-label" for="ts_hostname"><?php echo t('vpn.device_name'); ?></label>
                    <input type="text" name="ts_hostname" id="ts_hostname" class="form-control" value="aipbx" maxlength="63" pattern="[A-Za-z0-9]([A-Za-z0-9\-]*[A-Za-z0-9])?" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="ts_server"><?php echo t('vpn.ts_server'); ?></label>
                    <input type="url" name="ts_server" id="ts_server" class="form-control" placeholder="https://headscale.example.com">
                    <div class="u-muted u-fs-12"><?php echo t('vpn.ts_server_hint'); ?></div>
                </div>
            </div>
            <div class="form-group">
                <label class="u-check-label-6">
                    <input type="checkbox" name="ts_manage" value="1" class="u-accent">
                    <?php echo t('vpn.ts_manage'); ?>
                </label>
                <div class="u-muted u-fs-12"><?php echo t('vpn.ts_manage_hint'); ?></div>
            </div>
        <?php endif; ?>
        <button type="submit" name="ts_connect" value="1" class="btn btn-primary"><i class="fas fa-plug"></i> <?php echo t($ts['configured'] ? 'vpn.ts_reconnect' : 'vpn.ts_connect'); ?></button>
    </form>
<?php endif; ?>

<?php if ($tsLog !== null): ?>
    <div class="u-mt-16" id="vpnLog">
        <h4 class="u-fs-13 u-fw-700 u-mb-6"><i class="fas fa-scroll u-primary"></i> <?php echo t('vpn.show_log'); ?></h4>
        <pre class="u-card-pad u-m-0 u-overflow-x-auto u-fs-12 u-bg-bg-input u-r-8"><?php echo h($tsLog !== '' ? $tsLog : t('vpn.log_empty')); ?></pre>
    </div>
<?php endif; ?>
