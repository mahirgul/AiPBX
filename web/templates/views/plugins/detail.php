<?php
/**
 * Admin -> Plugins -> Detail / Settings Page (`/plugins/<slug>`)
 *
 * @var array<string, mixed> $plugin
 * @var array<string, mixed> $settings
 * @var array<string, mixed> $masked_settings
 * @var string|null $custom_view_path
 * @var string $csrf_token
 *
 * A custom view can define $pluginTabs as pane ID => uiTabs() item, can
 * override $pluginSettingsLabel for the standard settings pane, can set
 * $pluginDefaultTab for links that open a specific workflow, and can set
 * $pluginHideSettingsTab = true to suppress the generic settings_schema form.
 */

if (!function_exists('uiHint')) {
    require_once dirname(__DIR__, 3) . '/src/ui_helpers.php';
}

$slug = (string) ($plugin['slug'] ?? '');
$schema = $plugin['settings_schema'] ?? [];
$svcStatus = is_array($service_status ?? null) ? $service_status : ['isolated' => !empty($plugin['is_isolated'])];
$isIsolated = !empty($svcStatus['isolated']);
$lang = function_exists('getUserLanguage') ? getUserLanguage() : 'en';
$pluginTabs = [];
$pluginSettingsLabel = t('common.settings', 'Settings');
$pluginDefaultTab = '';
$pluginHideSettingsTab = false;
$customContent = '';
if ($custom_view_path !== null && is_file($custom_view_path)) {
    ob_start();
    try {
        (static function () use (
            $custom_view_path, $plugin, $settings, $masked_settings, $csrf_token, $lang, $slug, $schema,
            &$pluginTabs, &$pluginSettingsLabel, &$pluginDefaultTab, &$pluginHideSettingsTab
        ): void {
            require $custom_view_path;
        })();
        $customContent = ob_get_clean();
    } catch (\Throwable $pluginUiErr) {
        ob_end_clean();
        $pluginTabs = [];
        $pluginHideSettingsTab = false;
        $customContent = '<div class="alert alert-danger"><i class="fas fa-exclamation-triangle"></i> Plugin UI Error: '
            . htmlspecialchars($pluginUiErr->getMessage()) . '</div>';
    }
}
$showGenericSettings = !empty($schema) && !$pluginHideSettingsTab;
// show_when: which fields depend on others, and which are shown for the saved values.
$settingsConditions = $showGenericSettings && is_array($schema) ? PluginSettingsVisibility::conditions($schema) : [];
$settingsShown = $settingsConditions !== [] ? PluginSettingsVisibility::visibleKeys($schema, is_array($settings ?? null) ? $settings : []) : [];
if ($pluginTabs !== []) {
    if ($showGenericSettings) {
        if ($pluginDefaultTab !== '' && isset($pluginTabs[$pluginDefaultTab])) {
            $pluginTabs['plugin-settings'] = ['label' => $pluginSettingsLabel, 'icon' => 'fa-cog'];
        } else {
            $pluginTabs = ['plugin-settings' => ['label' => $pluginSettingsLabel, 'icon' => 'fa-cog']] + $pluginTabs;
        }
    }
    $pluginTabs['plugin-isolation'] = [
        'label' => t('plugins.isolation_title', 'Isolation & Sandbox'),
        'icon' => 'fa-shield-halved',
    ];
}
$requestedPluginTab = (string) ($_GET['tab'] ?? '');
$initialPluginTab = $pluginTabs !== []
    ? (isset($pluginTabs[$requestedPluginTab])
        ? $requestedPluginTab
        : (isset($pluginTabs[$pluginDefaultTab]) ? $pluginDefaultTab : (string) array_key_first($pluginTabs)))
    : '';

$isolationModeBadge = $isIsolated
    ? '<span class="badge badge-info u-fs-11">' . htmlspecialchars(t('plugins.mode_isolated', 'Isolated systemd + Unix socket')) . '</span>'
    : '<span class="badge badge-secondary u-fs-11">' . htmlspecialchars(t('plugins.mode_legacy', 'In-process (PHP)')) . '</span>';
$isolationActionsHtml = '';
if ($isIsolated) {
    ob_start();
    ?>
    <div class="page-actions">
        <button type="button" class="btn btn-icon btn-secondary btn-sm" id="pluginLogsBtn" data-tip="<?php echo htmlspecialchars(t('plugins.btn_view_logs', 'View Logs'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('plugins.btn_view_logs', 'View Logs'), ENT_QUOTES); ?>">
            <i class="fas fa-file-lines" aria-hidden="true"></i>
        </button>
        <form method="POST" class="u-d-inline" id="pluginRestartForm">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <input type="hidden" name="restart_plugin_service" value="1">
            <button type="submit" class="btn btn-icon btn-primary btn-sm" id="pluginRestartBtn" data-tip="<?php echo htmlspecialchars(t('plugins.btn_restart_service', 'Restart Service'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('plugins.btn_restart_service', 'Restart Service'), ENT_QUOTES); ?>"<?php echo empty($plugin['enabled']) ? ' disabled' : ''; ?>>
                <i class="fas fa-rotate-right" aria-hidden="true"></i>
            </button>
        </form>
    </div>
    <?php
    $isolationActionsHtml = ob_get_clean();
}

ob_start();
?>
<div<?php echo $pluginTabs === [] ? ' class="card u-mb-20"' : ''; ?> id="pluginIsolationCard"
    data-slug="<?php echo htmlspecialchars($slug); ?>"
    data-csrf="<?php echo htmlspecialchars($csrf_token); ?>"
    data-text-loading="<?php echo htmlspecialchars(t('common.loading', 'Loading…')); ?>"
    data-text-empty-logs="<?php echo htmlspecialchars(t('plugins.logs_empty', 'No log entries yet.')); ?>"
    data-text-error="<?php echo htmlspecialchars(t('plugins.err_service_action', 'Could not communicate with plugin service manager.')); ?>"
    data-text-connected="<?php echo htmlspecialchars(t('plugins.socket_connected', 'Listening')); ?>"
    data-text-offline="<?php echo htmlspecialchars(t('plugins.socket_offline', 'Offline')); ?>"
    data-text-active="<?php echo htmlspecialchars(t('common.active', 'Active')); ?>"
    data-text-inactive="<?php echo htmlspecialchars(t('common.passive', 'Disabled')); ?>"
    data-text-failed="<?php echo htmlspecialchars(t('plugins.unit_failed', 'Failed')); ?>">
    <?php if ($pluginTabs === []): ?>
        <div class="card-header">
            <div class="card-title">
                <i class="fas fa-shield-halved u-primary"></i>
                <?php echo htmlspecialchars(t('plugins.isolation_title', 'Isolation & Sandbox')); ?>
                <?php echo $isolationModeBadge; ?>
            </div>
            <?php echo $isolationActionsHtml; ?>
        </div>
    <?php else: ?>
        <div class="u-flex-between u-wrap u-gap-12 u-mb-12">
            <div><?php echo $isolationModeBadge; ?></div>
            <?php echo $isolationActionsHtml; ?>
        </div>
    <?php endif; ?>

    <?php if ($isIsolated): ?>
        <?php
        $activeState = (string)($svcStatus['active_state'] ?? 'inactive');
        $subState = (string)($svcStatus['sub_state'] ?? '');
        $unitBadgeClass = $activeState === 'active'
            ? 'badge-success'
            : ($activeState === 'failed' ? 'badge-danger' : 'badge-warning');
        $unitStateLabel = $activeState === 'active'
            ? t('common.active', 'Active') . ($subState !== '' ? ' (' . $subState . ')' : '')
            : ($activeState === 'failed' ? t('plugins.unit_failed', 'Failed') : t('common.passive', 'Disabled'));
        $sockConnected = !empty($svcStatus['socket_exists']) && !empty($svcStatus['health_ok']);
        $sockBadgeClass = $sockConnected
            ? 'badge-success'
            : (!empty($svcStatus['socket_exists']) ? 'badge-warning' : 'badge-secondary');
        $sockLabel = $sockConnected
            ? t('plugins.socket_connected', 'Listening')
            : t('plugins.socket_offline', 'Offline');
        $netMode = (string)($svcStatus['network'] ?? 'none');
        $netHint = match ($netMode) {
            'loopback'        => t('plugins.network_loopback', 'loopback (localhost only)'),
            'outbound'        => t('plugins.network_outbound', 'outbound (AF_UNIX + AF_INET/6)'),
            'outbound_public' => t('plugins.network_outbound_public', 'outbound_public (public internet only; private & loopback IPs blocked)'),
            default           => t('plugins.network_none', 'none (PrivateNetwork, AF_UNIX only)'),
        };
        ?>
        <div class="plugin-isolation-grid">
            <div class="plugin-isolation-item">
                <div class="plugin-isolation-label"><?php echo htmlspecialchars(t('plugins.isolation_mode', 'Execution Mode')); ?></div>
                <div class="plugin-isolation-value">
                    <span class="u-fw-600"><?php echo htmlspecialchars(t('plugins.mode_isolated', 'Isolated systemd + Unix socket')); ?></span>
                    <div class="u-muted u-fs-12 u-mt-4">
                        <?php echo htmlspecialchars(t('plugins.isolation_runtime', 'Runtime')); ?>:
                        <code><?php echo htmlspecialchars((string)($svcStatus['runtime'] ?? '')); ?></code>
                    </div>
                </div>
            </div>
            <div class="plugin-isolation-item">
                <div class="plugin-isolation-label"><?php echo htmlspecialchars(t('plugins.isolation_unit', 'Systemd Unit')); ?></div>
                <div class="plugin-isolation-value">
                    <span class="badge u-fs-11 <?php echo htmlspecialchars($unitBadgeClass); ?>" id="pluginUnitStateBadge">
                        <?php echo htmlspecialchars($unitStateLabel); ?>
                    </span>
                    <div class="u-muted u-fs-12 u-mt-4">
                        <code><?php echo htmlspecialchars((string)($svcStatus['unit'] ?? ('aipbx-plugin-' . $slug . '.service'))); ?></code>
                    </div>
                </div>
            </div>
            <div class="plugin-isolation-item">
                <div class="plugin-isolation-label"><?php echo htmlspecialchars(t('plugins.isolation_socket', 'Unix Socket')); ?></div>
                <div class="plugin-isolation-value">
                    <span class="badge u-fs-11 <?php echo htmlspecialchars($sockBadgeClass); ?>" id="pluginSocketStateBadge">
                        <?php echo htmlspecialchars($sockLabel); ?>
                    </span>
                    <div class="u-muted u-fs-12 u-mt-4">
                        <code><?php echo htmlspecialchars((string)($svcStatus['socket_path'] ?? '')); ?></code>
                    </div>
                </div>
            </div>
            <div class="plugin-isolation-item">
                <div class="plugin-isolation-label"><?php echo htmlspecialchars(t('plugins.isolation_network', 'Network Policy')); ?></div>
                <div class="plugin-isolation-value">
                    <code><?php echo htmlspecialchars($netHint); ?></code>
                </div>
            </div>
            <div class="plugin-isolation-item">
                <div class="plugin-isolation-label"><?php echo htmlspecialchars(t('plugins.isolation_limits', 'Resource Limits')); ?></div>
                <div class="plugin-isolation-value">
                    <code>MemoryMax=<?php echo htmlspecialchars((string)($svcStatus['memory_max'] ?? '256M')); ?></code> ·
                    <code>CPUQuota=<?php echo htmlspecialchars((string)($svcStatus['cpu_quota'] ?? '50%')); ?></code>
                </div>
            </div>
            <div class="plugin-isolation-item">
                <div class="plugin-isolation-label"><?php echo htmlspecialchars(t('plugins.isolation_http', 'Public HTTP Proxy')); ?></div>
                <div class="plugin-isolation-value">
                    <?php if (!empty($svcStatus['public_http'])): ?>
                        <span class="badge badge-success u-fs-11"><?php echo htmlspecialchars(t('common.yes', 'Yes')); ?></span>
                        <div class="u-muted u-fs-12 u-mt-4"><code>/api/plugins/<?php echo htmlspecialchars($slug); ?>/</code></div>
                    <?php else: ?>
                        <span class="badge badge-secondary u-fs-11"><?php echo htmlspecialchars(t('plugins.http_internal_only', 'Internal socket only')); ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php else: ?>
        <div class="plugin-isolation-grid">
            <div class="plugin-isolation-item">
                <div class="plugin-isolation-label"><?php echo htmlspecialchars(t('plugins.isolation_mode', 'Execution Mode')); ?></div>
                <div class="plugin-isolation-value">
                    <span class="u-fw-600"><?php echo htmlspecialchars(t('plugins.mode_legacy', 'In-process (PHP)')); ?></span>
                    <?php echo uiHint(t('plugins.legacy_isolation_note', 'This lightweight plugin runs directly inside the portal PHP process without a separate background service. Only plugins that declare a "service" object in plugin.json use an isolated systemd + Unix socket sandbox.')); ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php
$isolationHtml = ob_get_clean();
?>

<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/plugins.css'); ?>">
<div class="card<?php echo $pluginTabs !== [] ? ' tabbed-page' : ''; ?> u-mb-20"<?= $pluginTabs !== [] ? ' data-plugin-settings-tabs' : '' ?>>
    <?php echo uiPageHeaderOpen((string) $plugin['icon'], htmlspecialchars($plugin['name']), 'pluginDetailHelpBox'); ?>
        <?php if ($plugin['enabled']): ?>
            <span class="badge badge-success u-fs-11 u-ml-4"><?php echo htmlspecialchars(t('common.active', 'Enabled')); ?></span>
        <?php else: ?>
            <span class="badge badge-warning u-fs-11 u-ml-4"><?php echo htmlspecialchars(t('common.passive', 'Disabled')); ?></span>
        <?php endif; ?>
    <?php echo uiPageHeaderActions(); ?>
        <?php if (!empty($plugin['settings_url']) && (string)$plugin['settings_url'] !== '/plugins/' . $slug): ?>
            <a href="<?php echo htmlspecialchars((string)$plugin['settings_url']); ?>" class="btn btn-icon btn-primary btn-sm" data-tip="<?php echo htmlspecialchars(t('plugins.btn_configure', 'Open / Configure'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('plugins.btn_configure', 'Open / Configure'), ENT_QUOTES); ?>">
                <i class="fas fa-sliders-h" aria-hidden="true"></i>
            </a>
        <?php endif; ?>
        <a href="/plugins" class="btn btn-icon btn-secondary btn-sm" data-tip="<?php echo htmlspecialchars(t('plugins.back_to_catalog', 'Back to Plugin Catalog'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('plugins.back_to_catalog', 'Back to Plugin Catalog'), ENT_QUOTES); ?>">
            <i class="fas fa-arrow-left" aria-hidden="true"></i>
        </a>
    <?php echo uiPageHeaderClose(); ?>

    <?php echo uiHelpBoxOpen('pluginDetailHelpBox', htmlspecialchars($plugin['name']) . ' (v' . htmlspecialchars($plugin['version']) . ')'); ?>
        <?php echo htmlspecialchars($plugin['description']); ?>
    <?php echo uiHelpBoxClose(); ?>

    <?php if ($pluginTabs !== []): ?>
        <div data-plugin-tab-bar><?php echo uiTabs($pluginTabs, $initialPluginTab); ?></div>
    <?php endif; ?>

    <?php if ($showGenericSettings): ?>
        <?php if ($pluginTabs !== []): ?><section id="plugin-settings" class="u-pt-16" data-tab-pane="plugin-settings" role="tabpanel"<?= $initialPluginTab === 'plugin-settings' ? '' : ' hidden' ?>><?php endif; ?>
        <form method="POST"<?= $pluginTabs === [] ? ' class="u-p-20"' : '' ?><?= $settingsConditions !== [] ? ' data-plugin-settings-form' : '' ?>>
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <input type="hidden" name="save_plugin_settings" value="1">

            <div class="<?= $pluginTabs !== [] ? 'u-grid-2' : 'u-d-grid u-gtc-repeat-auto-fit-minmax-280-1fr u-gap-16' ?>">
                <?php foreach ($schema as $field): ?>
                    <?php
                    $fKey = (string)($field['key'] ?? '');
                    if ($fKey === '') continue;
                    $fLabel = PluginManager::localizeText($slug, 'settings.' . $fKey . '.label', is_array($field['label_i18n'] ?? null) ? $field['label_i18n'] : null, (string)($field['label'] ?? $fKey), $lang);
                    $fHelp = PluginManager::localizeText($slug, 'settings.' . $fKey . '.help', is_array($field['help_i18n'] ?? null) ? $field['help_i18n'] : null, (string)($field['help'] ?? ''), $lang);
                    $fType = (string)($field['type'] ?? 'text');
                    $isSecret = !empty($field['secret']);
                    $curVal = (string)($settings[$fKey] ?? ($field['default'] ?? ''));
                    $maskedVal = (string)($masked_settings[$fKey] ?? '');
                    ?>
                    <?php
                    $fCondition = $settingsConditions[$fKey] ?? null;
                    $fAttrs = '';
                    if ($fCondition !== null) {
                        $fAttrs = ' data-setting-key="' . htmlspecialchars($fKey, ENT_QUOTES) . '"'
                            . ' data-show-when="' . htmlspecialchars((string) json_encode($fCondition, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE), ENT_QUOTES) . '"'
                            . (($settingsShown[$fKey] ?? true) ? '' : ' hidden');
                    }
                    ?>
                    <div class="form-group"<?= $fAttrs ?>>
                        <label class="form-label u-fw-600">
                            <?php echo htmlspecialchars($fLabel); ?>
                            <?php if ($isSecret && $maskedVal !== ''): ?>
                                <span class="badge badge-info u-fs-11"><?php echo htmlspecialchars($maskedVal); ?></span>
                            <?php endif; ?>
                            <?php if ($fHelp !== '' && $fType !== 'boolean' && $fType !== 'checkbox'): ?>
                                <?php echo uiHint($fHelp); ?>
                            <?php endif; ?>
                        </label>
                        <?php if ($fType === 'boolean' || $fType === 'checkbox'): ?>
                            <div class="u-mt-6">
                                <label class="u-d-inline-flex u-ai-center u-gap-8 u-pointer">
                                    <input type="checkbox" name="<?php echo htmlspecialchars($fKey); ?>" value="1" <?php echo ($curVal === '1' || $curVal === 'true' || $curVal === 'yes') ? 'checked' : ''; ?>>
                                    <span><?php echo htmlspecialchars($fHelp !== '' ? $fHelp : $fLabel); ?></span>
                                </label>
                            </div>
                        <?php elseif ($fType === 'select' && !empty($field['options']) && is_array($field['options'])): ?>
                            <select name="<?php echo htmlspecialchars($fKey); ?>" class="form-control">
                                <?php
                                $optI18nMap = is_array($field['options_i18n'] ?? null) ? $field['options_i18n'] : [];
                                foreach ($field['options'] as $optVal => $optLabel):
                                    $val = is_array($optLabel) ? (string)($optLabel['value'] ?? (string)$optVal) : (string)$optVal;
                                    $rawLbl = is_array($optLabel) ? (string)($optLabel['label'] ?? $optLabel['value'] ?? (string)$optVal) : (string)$optLabel;
                                    $legacyOptI18n = is_array($optLabel) && is_array($optLabel['label_i18n'] ?? null)
                                        ? $optLabel['label_i18n']
                                        : (is_array($optI18nMap[$val] ?? null) ? $optI18nMap[$val] : null);
                                    $lbl = PluginManager::localizeText($slug, 'settings.' . $fKey . '.options.' . $val, $legacyOptI18n, $rawLbl, $lang);
                                ?>
                                    <option value="<?php echo htmlspecialchars($val); ?>" <?php echo $curVal === $val ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($lbl); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif (in_array($fType, ['roles', 'users', 'extensions'], true)): ?>
                            <?php echo uiCheckPicker([
                                'name' => $fKey . '[]',
                                'id' => 'plugin_setting_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $fKey),
                                'items' => PluginManager::schemaPickerOptions($field),
                                'selected' => $curVal,
                                'sent_field' => $fKey . '_present',
                                'columns' => 'compact',
                                'max_height' => 190,
                            ]); ?>
                        <?php elseif ($fType === 'textarea'): ?>
                            <textarea name="<?php echo htmlspecialchars($fKey); ?>" class="form-control" rows="3"><?php echo htmlspecialchars($isSecret ? '' : $curVal); ?></textarea>
                        <?php else: ?>
                            <input
                                type="<?php echo $isSecret ? 'password' : ($fType === 'number' ? 'number' : 'text'); ?>"
                                name="<?php echo htmlspecialchars($fKey); ?>"
                                class="form-control"
                                value="<?php echo htmlspecialchars($isSecret ? '' : $curVal); ?>"
                                placeholder="<?php echo htmlspecialchars($isSecret && $maskedVal !== '' ? '•••••••• (' . $maskedVal . ')' : (string)($field['placeholder'] ?? '')); ?>"
                            >
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="u-mt-20 u-d-flex u-jc-flex-end">
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save"></i> <?php echo htmlspecialchars(t('common.save', 'Save Settings')); ?>
                </button>
            </div>
        </form>
        <?php if ($pluginTabs !== []): ?></section><?php endif; ?>
    <?php endif; ?>
    <?php if ($pluginTabs !== []): ?>
        <?php
        $preparedCustomContent = (string) preg_replace_callback(
            '/<section\b([^>]*\bid=(["\'])([A-Za-z0-9_-]+)\2[^>]*)>/i',
            static function (array $m) use ($pluginTabs, $initialPluginTab): string {
                $attrs = $m[1];
                $secId = $m[3];
                if (!isset($pluginTabs[$secId])) {
                    return $m[0];
                }
                if (stripos($attrs, 'data-tab-pane=') === false) {
                    $attrs .= ' data-tab-pane="' . htmlspecialchars($secId, ENT_QUOTES) . '"';
                }
                if (stripos($attrs, 'role=') === false) {
                    $attrs .= ' role="tabpanel"';
                }
                if ($secId !== $initialPluginTab && preg_match('/\bhidden\b/i', $attrs) !== 1) {
                    $attrs .= ' hidden';
                }
                return '<section' . $attrs . '>';
            },
            $customContent
        );
        ?>
        <?= $preparedCustomContent ?>
        <section id="plugin-isolation" class="u-pt-16" data-tab-pane="plugin-isolation" role="tabpanel"<?= $initialPluginTab === 'plugin-isolation' ? '' : ' hidden' ?>>
            <?= $isolationHtml ?>
        </section>
    <?php endif; ?>
</div>

<?php if ($pluginTabs === []): ?>
    <?= $customContent ?>
    <?= $isolationHtml ?>
<?php endif; ?>

<?php if ($isIsolated): ?>
    <div class="modal-overlay" id="pluginLogsModal">
        <div class="modal-card plugin-logs-modal-card">
            <div class="modal-header">
                <h3 class="u-title">
                    <i class="fas fa-terminal u-primary"></i>
                    <?php echo htmlspecialchars(t('plugins.logs_modal_title', 'Isolated Service Logs')); ?>
                    <code class="u-fs-12 u-ml-8">aipbx-plugin-<?php echo htmlspecialchars($slug); ?>.service</code>
                </h3>
                <button type="button" class="btn btn-secondary btn-sm" id="pluginLogsCloseBtn" aria-label="<?php echo htmlspecialchars(t('common.close', 'Close')); ?>">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="modal-body">
                <div class="u-flex-between u-mb-10">
                    <span class="u-muted u-fs-12"><?php echo htmlspecialchars(t('plugins.logs_hint', 'Recent systemd journal entries for this isolated plugin unit.')); ?></span>
                    <button type="button" class="btn btn-secondary btn-sm" id="pluginLogsRefreshBtn">
                        <i class="fas fa-sync-alt"></i> <?php echo htmlspecialchars(t('common.refresh', 'Refresh')); ?>
                    </button>
                </div>
                <pre id="pluginLogsOutput" class="plugin-logs-pre"><?php echo htmlspecialchars(t('common.loading', 'Loading…')); ?></pre>
                <?php echo uiModalFooter(false, false, '', '', '<button type="button" class="btn btn-secondary" id="pluginLogsFooterCloseBtn"><i class="fas fa-times"></i> ' . htmlspecialchars(t('common.close', 'Close')) . '</button>'); ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php if ($settingsConditions !== []): ?>
    <script src="<?php echo asset('/assets/js/plugin-settings-show-when.js'); ?>" defer></script>
<?php endif; ?>
