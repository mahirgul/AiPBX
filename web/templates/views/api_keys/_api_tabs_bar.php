<?php
/**
 * Shared tab navigation bar for API Keys, Outbound Webhooks, and Connections.
 * Expects $apiActiveTab ('api' | 'webhooks' | 'connections').
 */
$apiTabs = [
    'api' => [
        'label' => t('sidebar.item_api_keys'),
        'icon' => 'fa-key',
        'href' => '/api-keys',
    ],
    'webhooks' => [
        'label' => t('sidebar.item_webhooks'),
        'icon' => 'fa-satellite-dish',
        'href' => '/webhooks',
    ],
    'connections' => [
        'label' => t('sidebar.item_connections'),
        'icon' => 'fa-link',
        'href' => '/connections',
    ],
];
?>
<div class="u-mb-16">
    <?php echo uiTabs($apiTabs, $apiActiveTab ?? 'api'); ?>
</div>
