<?php

return static function (?array $mcpPolicy, callable $mcpEscape): void {
    ?>
<label class="form-label">
    <?php echo t('pbx_mcp.key_tools'); ?>
    <select class="form-control" name="tool_mode">
        <option value="inherit" <?php echo $mcpPolicy === null ? 'selected' : ''; ?>><?php echo t('pbx_mcp.inherit_tools'); ?></option>
        <option value="restricted" <?php echo $mcpPolicy !== null ? 'selected' : ''; ?>><?php echo t('pbx_mcp.selected_tools'); ?></option>
    </select>
</label>
<div class="u-grid-2 u-mb-12">
    <?php foreach (array_keys(PbxMcpQueries::TOOLS) as $mcpToolName): ?>
        <?php if (PbxMcpOAuth::toolScope($mcpToolName) !== null) { continue; } ?>
        <label class="u-d-inline-flex u-ai-center u-gap-8">
            <input type="checkbox" name="key_tools[]" value="<?php echo $mcpEscape($mcpToolName); ?>" <?php echo in_array($mcpToolName, $mcpPolicy ?? [], true) ? 'checked' : ''; ?>>
            <?php echo t('pbx_mcp.tool_' . $mcpToolName); ?>
        </label>
    <?php endforeach; ?>
</div>
<?php
};
