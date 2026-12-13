<?php

require_once dirname(__DIR__) . '/PbxMcpAdmin.php';

$mcpEscape = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES);
$mcpKeys = PbxMcpAdmin::keys();
$mcpNewToken = PbxMcpAdmin::createdToken();
$mcpTools = PbxMcpQueries::enabledTools(PbxMcpQueries::savedToolSelection());
$mcpRenderPolicy = require __DIR__ . '/tool_policy.php';
$mcpCsrf = $mcpEscape(getCSRFToken());
$mcpOAuthConfigured = PbxMcpOAuth::configuration() !== null;
$mcpPending = PbxMcpProposals::pending();

$pluginTabs = [
    'mcp-connection' => ['label' => t('pbx_mcp.connection'), 'icon' => 'fa-plug'],
    'mcp-keys' => ['label' => t('pbx_mcp.keys'), 'icon' => 'fa-key'],
    'mcp-tools' => ['label' => t('pbx_mcp.tools'), 'icon' => 'fa-wrench'],
    'mcp-call-control' => ['label' => t('pbx_mcp.call_control'), 'icon' => 'fa-phone-volume'],
    'mcp-proposals' => ['label' => t('pbx_mcp.proposals'), 'icon' => 'fa-clipboard-check'],
];
?>

<section id="mcp-connection" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?php echo t('pbx_mcp.connection'); ?></h2>
    <label class="form-label" for="mcp-endpoint"><?php echo t('pbx_mcp.endpoint'); ?></label>
    <div class="u-d-flex u-gap-8">
        <input class="form-control" id="mcp-endpoint" type="text" value="<?php echo $mcpEscape(PbxMcpAdmin::endpoint()); ?>" readonly>
        <button class="btn btn-secondary btn-sm" type="button" onclick="UIHelper.copyToClipboard(document.getElementById('mcp-endpoint').value)">
            <?php echo t('common.copy'); ?>
        </button>
    </div>
    <p class="u-muted u-mt-8"><?php echo t('pbx_mcp.connection_help'); ?></p>
    <p class="u-muted"><?php echo t($mcpOAuthConfigured ? 'pbx_mcp.oauth_ready' : 'pbx_mcp.oauth_unconfigured'); ?></p>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo $mcpCsrf; ?>">
        <button type="submit" class="btn btn-secondary btn-sm" name="mcp_action" value="test">
            <?php echo t('pbx_mcp.test'); ?>
        </button>
    </form>
</section>

<section id="mcp-keys" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?php echo t('pbx_mcp.keys'); ?></h2>
    <?php if ($mcpNewToken !== ''): ?>
        <div class="alert alert-success">
            <label class="form-label" for="mcp-new-token"><?php echo t('api_keys.new_token_warning'); ?></label>
            <div class="u-d-flex u-gap-8">
                <input class="form-control" id="mcp-new-token" type="text" readonly value="<?php echo $mcpEscape($mcpNewToken); ?>">
                <button class="btn btn-secondary btn-sm" type="button" onclick="UIHelper.copyToClipboard(document.getElementById('mcp-new-token').value)">
                    <?php echo t('common.copy'); ?>
                </button>
            </div>
        </div>
    <?php endif; ?>
    <form method="post" autocomplete="off" class="u-mb-20">
        <input type="hidden" name="csrf_token" value="<?php echo $mcpCsrf; ?>">
        <input type="hidden" name="creation_nonce" value="<?php echo $mcpEscape(PbxMcpAdmin::creationNonce()); ?>">
        <div class="u-grid-2">
            <div class="form-group">
                <label class="form-label" for="mcp-key-name"><?php echo t('api_keys.field_name'); ?></label>
                <input class="form-control" id="mcp-key-name" name="name" maxlength="120" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="mcp-allowed-ips"><?php echo t('api_keys.field_ips'); ?></label>
                <input class="form-control" id="mcp-allowed-ips" name="allowed_ips">
            </div>
            <div class="form-group">
                <label class="form-label" for="mcp-lifetime"><?php echo t('pbx_mcp.key_lifetime'); ?></label>
                <select class="form-control" id="mcp-lifetime" name="lifetime">
                    <?php foreach ([7, 30, 90] as $mcpDays): ?>
                        <option value="<?php echo $mcpDays; ?>" <?php echo $mcpDays === 30 ? 'selected' : ''; ?>>
                            <?php echo sprintf(t('pbx_mcp.days'), $mcpDays); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="mcp-rate-limit"><?php echo t('api_keys.field_rate_limit'); ?></label>
                <input class="form-control" id="mcp-rate-limit" name="rate_limit" type="number" min="10" max="10000" value="30" required>
            </div>
        </div>
        <details class="u-mb-12">
            <summary><?php echo t('pbx_mcp.key_tools'); ?></summary>
            <?php $mcpRenderPolicy(null, $mcpEscape, false); ?>
        </details>
        <button type="submit" class="btn btn-primary btn-sm" name="mcp_action" value="create_key"><?php echo t('api_keys.btn_create_submit'); ?></button>
    </form>

    <?php echo uiTableOpen([t('api_keys.col_name'), t('common.status'), t('pbx_mcp.expires'), t('api_keys.col_restrictions'), t('api_keys.col_last_used'), t('pbx_mcp.key_tools'), t('common.actions')], ['search' => false]); ?>
    <?php if ($mcpKeys === []): ?>
        <?php echo uiTableEmptyRow(7, t('pbx_mcp.no_keys')); ?>
    <?php endif; ?>
    <?php foreach ($mcpKeys as $mcpKey): ?>
        <?php
        $mcpKeyStatus = empty($mcpKey['is_active']) ? 'common.passive'
            : (!empty($mcpKey['expires_at']) && strtotime((string) $mcpKey['expires_at']) <= time() ? 'pbx_mcp.expired' : 'common.active');
        $mcpPolicy = PbxMcpAccess::keySelection($mcpKey['scopes']);
        ?>
        <tr>
            <td><?php echo $mcpEscape($mcpKey['name']); ?><br><code><?php echo $mcpEscape($mcpKey['token_prefix']); ?></code></td>
            <td><?php echo t($mcpKeyStatus); ?></td>
            <td><?php echo $mcpEscape($mcpKey['expires_at'] ?? t('pbx_mcp.never')); ?></td>
            <td><?php echo $mcpEscape($mcpKey['allowed_ips'] ?: t('api_keys.any_ip')); ?><br><?php echo sprintf(t('pbx_mcp.requests_per_minute'), (int) $mcpKey['rate_limit_per_min']); ?></td>
            <td><?php echo $mcpEscape($mcpKey['last_used_at'] ?? t('pbx_mcp.never')); ?></td>
            <?php $mcpKeyCallControl = PbxMcpAccess::hasCallControl($mcpKey['scopes']); ?>
            <td>
                <details>
                    <summary>
                        <?php echo $mcpPolicy === null ? t('pbx_mcp.inherit_tools') : sprintf(t('pbx_mcp.selected_tool_count'), count($mcpPolicy)); ?>
                        <?php if ($mcpKeyCallControl): ?>
                            <span class="badge badge-warning"><?php echo t('pbx_mcp.key_call_control_badge'); ?></span>
                        <?php endif; ?>
                    </summary>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?php echo $mcpCsrf; ?>">
                        <input type="hidden" name="token_id" value="<?php echo (int) $mcpKey['id']; ?>">
                        <input type="hidden" name="mcp_action" value="save_key_tools">
                        <?php $mcpRenderPolicy($mcpPolicy, $mcpEscape, $mcpKeyCallControl); ?>
                        <?php echo uiSaveButton(); ?>
                    </form>
                </details>
            </td>
            <td>
                <form method="post" onsubmit="return confirm(this.dataset.confirm)" data-confirm="<?php echo $mcpEscape(t('api_keys.confirm_revoke')); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $mcpCsrf; ?>">
                    <input type="hidden" name="token_id" value="<?php echo (int) $mcpKey['id']; ?>">
                    <button type="submit" class="btn btn-danger btn-xs" name="mcp_action" value="revoke_key"><?php echo t('pbx_mcp.revoke'); ?></button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php echo uiTableClose(); ?>
</section>

<section id="mcp-tools" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?php echo t('pbx_mcp.tools'); ?></h2>
    <p class="u-muted"><?php echo t('pbx_mcp.tools_help'); ?></p>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo $mcpCsrf; ?>">
        <input type="hidden" name="mcp_action" value="save_tools">
        <div class="u-grid-2 u-mb-12">
            <?php foreach (array_keys(PbxMcpQueries::TOOLS) as $mcpName): ?>
                <label class="u-d-inline-flex u-ai-center u-gap-8">
                    <input type="checkbox" name="tools[]" value="<?php echo $mcpEscape($mcpName); ?>" <?php echo isset($mcpTools[$mcpName]) ? 'checked' : ''; ?>>
                    <?php echo t('pbx_mcp.tool_' . $mcpName); ?>
                </label>
            <?php endforeach; ?>
        </div>
        <?php echo uiSaveButton(); ?>
    </form>
</section>

<section id="mcp-call-control" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?php echo t('pbx_mcp.call_control'); ?></h2>
    <p class="u-muted u-mb-12"><?php echo t('pbx_mcp.call_control_help'); ?></p>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo $mcpCsrf; ?>">
        <input type="hidden" name="mcp_action" value="save_call_control">
        <div class="form-group u-mb-12">
            <label class="u-d-inline-flex u-ai-center u-gap-8">
                <input type="checkbox" name="call_control_enabled" value="1" <?php echo PbxMcpCallControl::enabled() ? 'checked' : ''; ?>>
                <span><?php echo t('pbx_mcp.call_control_enabled'); ?></span>
            </label>
        </div>
        <div class="form-group u-mb-12">
            <label class="u-d-inline-flex u-ai-center u-gap-8">
                <input type="checkbox" name="allow_external_call_control" value="1" <?php echo PbxMcpCallControl::allowExternal() ? 'checked' : ''; ?>>
                <span><?php echo t('pbx_mcp.call_control_allow_external'); ?></span>
                <?php echo uiHint(t('pbx_mcp.call_control_allow_external_help')); ?>
            </label>
        </div>
        <div class="form-group">
            <label class="form-label"><?php echo t('pbx_mcp.call_control_tools'); ?></label>
            <?php $mcpCallTools = PbxMcpCallControl::savedToolSelection() ?? PbxMcpCallControl::DEFAULT_ENABLED_TOOLS; ?>
            <div class="u-grid-2 u-mb-12">
                <?php foreach (array_keys(PbxMcpCallControl::TOOLS) as $mcpCallTool): ?>
                    <label class="u-d-inline-flex u-ai-center u-gap-8">
                        <input type="checkbox" name="call_control_tools[]" value="<?php echo $mcpEscape($mcpCallTool); ?>" <?php echo in_array($mcpCallTool, $mcpCallTools, true) ? 'checked' : ''; ?>>
                        <?php echo t('pbx_mcp.tool_' . $mcpCallTool); ?>
                    </label>
                <?php endforeach; ?>
            </div>
        </div>
        <?php echo uiSaveButton(); ?>
    </form>
</section>

<section id="mcp-proposals" class="u-pt-16 u-mb-20">
    <h2 class="u-fs-16 u-m-0-0-12"><?php echo t('pbx_mcp.proposals'); ?></h2>
    <form method="post" class="u-mb-20">
        <input type="hidden" name="csrf_token" value="<?php echo $mcpCsrf; ?>">
        <input type="hidden" name="mcp_action" value="save_proposals">
        <div class="form-group">
            <label class="form-label" for="mcp-write-mode"><?php echo t('pbx_mcp.write_mode'); ?></label>
            <select class="form-control" id="mcp-write-mode" name="write_mode">
                <?php $mcpWriteMode = PbxMcpProposals::mode(); ?>
                <?php foreach (PbxMcpProposals::MODES as $mcpMode): ?>
                    <option value="<?php echo $mcpEscape($mcpMode); ?>" <?php echo $mcpMode === $mcpWriteMode ? 'selected' : ''; ?>>
                        <?php echo t('pbx_mcp.write_mode_' . $mcpMode); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <small class="u-hint"><?php echo t('pbx_mcp.write_mode_help'); ?></small>
        </div>
        <?php echo uiSaveButton(); ?>
    </form>
    <?php echo uiTableOpen([t('pbx_mcp.proposal_extension'), t('pbx_mcp.proposal_change'), t('pbx_mcp.proposal_requester'), t('pbx_mcp.expires'), t('common.actions')], ['search' => false]); ?>
    <?php if ($mcpPending === []): ?>
        <?php echo uiTableEmptyRow(5, t('pbx_mcp.no_proposals')); ?>
    <?php endif; ?>
    <?php foreach ($mcpPending as $mcpEntry): ?>
        <?php $mcpProposal = $mcpEntry['value']; ?>
        <tr>
            <td><?php echo $mcpEscape($mcpProposal['extension']); ?></td>
            <td><?php echo t($mcpProposal['previous'] ? 'common.active' : 'common.passive'); ?> → <?php echo t($mcpProposal['enabled'] ? 'common.active' : 'common.passive'); ?></td>
            <td><?php echo (int) $mcpProposal['requester']; ?></td>
            <td><?php echo $mcpEscape(date('Y-m-d H:i:s', (int) $mcpProposal['expires'])); ?></td>
            <td>
                <form method="post" class="u-d-flex u-gap-8">
                    <input type="hidden" name="csrf_token" value="<?php echo $mcpCsrf; ?>">
                    <input type="hidden" name="proposal_id" value="<?php echo $mcpEscape($mcpEntry['key']); ?>">
                    <button type="submit" class="btn btn-primary btn-xs" name="mcp_action" value="approve_proposal"><?php echo t('pbx_mcp.approve'); ?></button>
                    <button type="submit" class="btn btn-secondary btn-xs" name="mcp_action" value="reject_proposal"><?php echo t('pbx_mcp.reject'); ?></button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php echo uiTableClose(); ?>
</section>
