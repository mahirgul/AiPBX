<?php
/**
 * Live Contacts & Favorites page (/contacts).
 * Rendered via ContactsController::index() inside templates/layout.php.
 */
?>
<link rel="stylesheet" href="<?php echo asset('/assets/css/pages/contacts.css'); ?>">

<div id="contacts-page">
    <div class="card">
        <?php echo uiPageHeader('fa-star', htmlspecialchars(t('contacts.title')), 'contactsHelpBox'); ?>
        <?php echo uiHelpBoxOpen('contactsHelpBox', t('contacts.help_title')); ?>
        <?php echo t('contacts.help_body'); ?>
        <?php echo uiHelpBoxClose(); ?>

        <div class="contacts-filter-bar">
            <div class="contacts-status-filters" role="group" aria-label="<?php echo t('contacts.filter_label'); ?>">
                <button type="button" class="contacts-filter-pill is-active" data-status="all" data-tip="<?php echo htmlspecialchars(t('contacts.filter_all'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('contacts.filter_all'), ENT_QUOTES); ?>"><i class="fas fa-border-all" aria-hidden="true"></i></button>
                <button type="button" class="contacts-filter-pill" data-status="available" data-tip="<?php echo htmlspecialchars(t('contacts.status_available'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('contacts.status_available'), ENT_QUOTES); ?>"><i class="fas fa-check-circle contacts-icon-available" aria-hidden="true"></i></button>
                <button type="button" class="contacts-filter-pill" data-status="busy" data-tip="<?php echo htmlspecialchars(t('contacts.status_busy'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('contacts.status_busy'), ENT_QUOTES); ?>"><i class="fas fa-phone-volume contacts-icon-busy" aria-hidden="true"></i></button>
                <button type="button" class="contacts-filter-pill" data-status="dnd" data-tip="<?php echo htmlspecialchars(t('contacts.status_dnd'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('contacts.status_dnd'), ENT_QUOTES); ?>"><i class="fas fa-minus-circle contacts-icon-dnd" aria-hidden="true"></i></button>
                <button type="button" class="contacts-filter-pill" data-status="offline" data-tip="<?php echo htmlspecialchars(t('contacts.status_offline'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('contacts.status_offline'), ENT_QUOTES); ?>"><i class="fas fa-moon contacts-icon-offline" aria-hidden="true"></i></button>
            </div>
            <div class="contacts-search-box">
                <i class="fas fa-search contacts-search-icon"></i>
                <input type="search" id="contacts-search-input" class="form-control contacts-search-input" placeholder="<?php echo t('contacts.search_placeholder'); ?>" aria-label="<?php echo t('contacts.search_placeholder'); ?>">
            </div>
            <button type="button" id="contacts-refresh-btn" class="btn btn-secondary btn-icon btn-sm u-r-8" data-tip="<?php echo htmlspecialchars(t('common.refresh'), ENT_QUOTES); ?>" aria-label="<?php echo htmlspecialchars(t('common.refresh'), ENT_QUOTES); ?>">
                <i class="fas fa-sync-alt" aria-hidden="true"></i>
            </button>
        </div>

        <div id="contacts-incall-hint" class="contacts-incall-hint" style="display: none;">
            <i class="fas fa-phone-volume"></i> <?php echo t('contacts.incall_hint'); ?>
        </div>
        <div id="contacts-grid" class="contacts-grid"></div>
    </div>
</div>

<script>
window.CONTACTS_INITIAL = <?php echo json_encode($contacts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
window.CONTACTS_EXTERNAL_FAVORITES = <?php echo json_encode($externalFavorites ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
window.CONTACTS_CAN_CHAT = <?php echo !empty($canChat) ? 'true' : 'false'; ?>;
</script>
<script src="<?php echo asset('/assets/js/contacts.js'); ?>"></script>
