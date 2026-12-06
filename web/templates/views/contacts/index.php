<?php
/**
 * Live Contacts & Favorites page (/contacts).
 * Rendered via ContactsController::index() inside templates/layout.php.
 */
?>
<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/contacts.css'); ?>">

<div id="contacts-page">
    <div class="card page-header-card">
        <?php echo uiPageHeaderOpen('fa-star', t('contacts.title'), 'contactsHelpBox'); ?>
        <span class="badge badge-success">
            <i class="fas fa-check-circle"></i>
            <?php echo t('contacts.status_available'); ?>:
            <strong id="contacts-count-available"><?php echo (int) $counts['available']; ?></strong>
        </span>
        <span class="badge badge-warning">
            <i class="fas fa-phone-alt"></i>
            <?php echo t('contacts.status_busy'); ?>:
            <strong id="contacts-count-busy"><?php echo (int) ($counts['busy'] + $counts['ringing']); ?></strong>
        </span>
        <span class="badge badge-danger">
            <i class="fas fa-ban"></i>
            <?php echo t('contacts.status_dnd'); ?>:
            <strong id="contacts-count-dnd"><?php echo (int) $counts['dnd']; ?></strong>
        </span>
        <?php echo uiPageHeaderActions(); ?>
        <button type="button" id="contacts-refresh-btn" class="btn btn-secondary btn-icon" title="<?php echo t('common.refresh'); ?>" aria-label="<?php echo t('common.refresh'); ?>">
            <i class="fas fa-sync-alt"></i>
        </button>
        <?php echo uiPageHeaderClose(); ?>
        <?php echo uiHelpBoxOpen('contactsHelpBox', t('contacts.help_title')); ?>
        <?php echo t('contacts.help_body'); ?>
        <?php echo uiHelpBoxClose(); ?>
    </div>

    <div class="card">
        <?php echo uiTabs([
            'favorites' => ['label' => t('contacts.tab_favorites'), 'icon' => 'fa-star', 'badge' => (string) $counts['favorites']],
            'all'       => ['label' => t('contacts.tab_all'), 'icon' => 'fa-users', 'badge' => (string) $counts['total']],
        ], $counts['favorites'] > 0 ? 'favorites' : 'all'); ?>

        <div class="contacts-toolbar">
            <div class="contacts-search-box">
                <i class="fas fa-search contacts-search-icon"></i>
                <input type="search" id="contacts-search-input" class="form-control contacts-search-input" placeholder="<?php echo t('contacts.search_placeholder'); ?>" aria-label="<?php echo t('contacts.search_placeholder'); ?>">
            </div>
            <div class="contacts-status-filters" role="group" aria-label="<?php echo t('contacts.filter_label'); ?>">
                <button type="button" class="contacts-filter-pill is-active" data-status="all"><?php echo t('contacts.filter_all'); ?></button>
                <button type="button" class="contacts-filter-pill" data-status="available"><?php echo t('contacts.status_available'); ?></button>
                <button type="button" class="contacts-filter-pill" data-status="busy"><?php echo t('contacts.status_busy'); ?></button>
                <button type="button" class="contacts-filter-pill" data-status="dnd"><?php echo t('contacts.status_dnd'); ?></button>
                <button type="button" class="contacts-filter-pill" data-status="offline"><?php echo t('contacts.status_offline'); ?></button>
            </div>
        </div>

        <div id="contacts-grid" class="contacts-grid"></div>
    </div>
</div>

<script>
window.CONTACTS_INITIAL = <?php echo json_encode($contacts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
window.CONTACTS_COUNTS = <?php echo json_encode($counts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
window.CONTACTS_CAN_CHAT = <?php echo !empty($canChat) ? 'true' : 'false'; ?>;
</script>
<script src="<?php echo asset('/assets/js/contacts.js'); ?>"></script>
