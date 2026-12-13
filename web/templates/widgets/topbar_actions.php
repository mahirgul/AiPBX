<?php
/**
 * Widget: topbar_actions — Admin notices bell & Pending Sync (Apply) dropdown.
 */
?>
<?php if (userHasRole('admin')): ?>
    <div class="header-notices-wrapper" id="header-notices">
        <button type="button" class="topbar-btn header-notices-btn" id="header-notices-btn" onclick="toggleNotices(event)"
                title="<?php echo htmlspecialchars(t('notices.title')); ?>" aria-label="<?php echo htmlspecialchars(t('notices.title')); ?>" aria-expanded="false">
            <i class="fas fa-bell"></i>
            <span class="header-notices-count" id="header-notices-count" hidden>0</span>
        </button>
        <div class="header-sync-dropdown header-notices-dropdown" id="header-notices-dropdown" role="dialog" aria-label="<?php echo htmlspecialchars(t('notices.title')); ?>">
            <div class="header-sync-dropdown-title"><i class="fas fa-bell"></i> <?php echo htmlspecialchars(t('notices.title')); ?></div>
            <div class="header-notices-list" id="header-notices-list"><div class="header-notices-empty"><?php echo htmlspecialchars(t('notices.loading')); ?></div></div>
            <a href="/health" class="header-notices-foot" onclick="closeNotices()"><?php echo htmlspecialchars(t('notices.all_checks')); ?> →</a>
        </div>
    </div>
<?php endif; ?>
<?php
if (!isset($pending_sync_count)) {
    require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
    $pending_sync_count = hasModulePermission('pending_sync', 'view') ? getPendingSyncCount() : 0;
}
if (hasModulePermission('pending_sync', 'view')):
?>
    <div class="header-sync-wrapper" id="header-pending-sync-container" style="display: <?php echo $pending_sync_count > 0 ? 'inline-flex' : 'none'; ?>;">
        <button type="button" class="btn header-sync-btn" id="header-sync-btn" onclick="toggleHeaderSyncDropdown(event)" title="<?php echo t('sidebar.pending_sync_tooltip'); ?>">
            <i class="fas fa-cloud-upload-alt"></i>
            <span class="header-sync-label"><?php echo t('sidebar.pending_sync_label'); ?></span>
            <span class="header-sync-count" id="header-pending-sync-count"><?php echo $pending_sync_count; ?></span>
            <i class="fas fa-chevron-down header-sync-arrow"></i>
        </button>

        <div class="header-sync-dropdown" id="headerSyncDropdown">
            <div class="header-sync-dropdown-title">
                <i class="fas fa-tasks"></i> <?php echo t('topbar.pending_changes_title'); ?> (<span id="header-sync-dropdown-count"><?php echo $pending_sync_count; ?></span>)
            </div>

            <?php if (hasModulePermission('pending_sync', 'edit')): ?>
            <button type="button" class="header-sync-dropdown-item" onclick="executeDirectPendingSync(event)">
                <div class="sync-item-icon sync-item-icon-direct">
                    <i class="fas fa-bolt"></i>
                </div>
                <div class="sync-item-text">
                    <div class="sync-item-title"><?php echo t('topbar.direct_apply'); ?></div>
                    <div class="sync-item-desc"><?php echo t('topbar.direct_apply_desc'); ?></div>
                </div>
            </button>
            <?php endif; ?>

            <a href="/pending-sync" class="header-sync-dropdown-item" onclick="closeHeaderSyncDropdown()">
                <div class="sync-item-icon sync-item-icon-review">
                    <i class="fas fa-list-check"></i>
                </div>
                <div class="sync-item-text">
                    <div class="sync-item-title"><?php echo t('topbar.review_apply'); ?></div>
                    <div class="sync-item-desc"><?php echo t('topbar.review_apply_desc'); ?></div>
                </div>
            </a>
        </div>
    </div>
<?php endif; ?>
