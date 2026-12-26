<?php

require_once __DIR__ . '/../core/PluginManager.php';

class CcAgentController extends BaseController
{
    public static function index(): void
    {
        static::requireRole(['admin', 'cc_manager', 'cc_agent']);

        $user = getCurrentUser();
        $agent_ext = $user['extension'] ?? '';
        $is_queue_agent = CcAgentRepository::isAssignedQueueAgent((string)$agent_ext);

        $page = ['title' => t('cc_agent.title')];

        // Access is allowed only to the real cc_agent role OR to a user
        // explicitly assigned as agent to at least one active queue.
        if (!userHasRole('cc_agent') && !$is_queue_agent) {
            static::renderPage('cc_agent/restricted', [], $page);
            return;
        }

        $page['extra_js'] = '<script>window.AGENT_EXT = ' . json_encode((string) $agent_ext) . ';</script>'
            . '<script src="' . asset('/assets/js/card_grid_layout.js') . '"></script>'
            . '<script src="' . asset('/assets/js/agent_ui.js') . '"></script>'
            . '<script src="' . asset('/assets/js/plugin_summary_cards.js') . '"></script>';

        try {
            // Plugins' summary cards (PluginManager::operatorSummaryCards()); a broken plugin never takes the page down.
            $pluginCards = PluginManager::operatorSummaryCards((array) $user);
        } catch (\Throwable $e) {
            error_log('operator summary cards: ' . $e->getMessage());
            $pluginCards = [];
        }
        static::renderPage('cc_agent/index', ['plugin_cards' => $pluginCards], $page);
    }
}
