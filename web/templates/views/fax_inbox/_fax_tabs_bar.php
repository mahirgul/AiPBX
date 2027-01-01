<?php
/**
 * Shared tab navigation bar for the unified Fax pages (Inbox / Sent / Send).
 * Expects $faxActiveTab ('inbox' | 'sent' | 'send').
 */
$faxTabs = [];
if (hasModulePermission('fax_inbox', 'view') || hasModulePermission('fax_inbox', 'access')) {
    $faxTabs['inbox'] = [
        'label' => t('sidebar.item_fax_inbox'),
        'icon' => 'fa-inbox',
        'href' => '/fax-inbox',
    ];
}
if (hasModulePermission('fax_sent', 'view') || hasModulePermission('fax_sent', 'access')) {
    $faxTabs['sent'] = [
        'label' => t('sidebar.item_fax_sent'),
        'icon' => 'fa-history',
        'href' => '/fax-sent',
    ];
}
if (hasModulePermission('fax_send', 'view') || hasModulePermission('fax_send', 'access')) {
    $faxTabs['send'] = [
        'label' => t('sidebar.item_fax_send'),
        'icon' => 'fa-paper-plane',
        'href' => '/fax-send',
    ];
}
if (count($faxTabs) > 1):
?>
<div class="u-mb-16">
    <?php echo uiTabs($faxTabs, $faxActiveTab ?? 'inbox'); ?>
</div>
<?php endif; ?>
