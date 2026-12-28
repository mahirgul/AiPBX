<?php
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../queue_helper.php';

/**
 * Queues page (/queues).
 * Renders templates/views/queues/index.php with assets/js/queues.js.
 * Logic: QueueRepository, QueueService.
 * POST actions: delete_queue, save_queue, toggle_status.
 * Admins only.
 */
class QueueController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        $notices = static::handlePost([
            'save_queue' => fn() => QueueService::saveQueue($_POST),
            'toggle_status' => fn() => QueueService::toggleStatus($_POST['queue_id'] ?? 0, static::csrfToken()),
            'delete_queue' => fn() => QueueService::deleteQueue($_POST['queue_id'] ?? 0, static::csrfToken()),
        ]);

        $queues = QueueRepository::allOrderedById();
        $all_agents = QueueRepository::extensionAgents();
        $queue_agents = QueueRepository::queueAgents();
        $queue_managers = QueueRepository::queueManagers();
        $legacy_agents = QueueRepository::assignedOutsideRole('members_json', QueueRepository::AGENT_ROLES);
        $legacy_managers = QueueRepository::assignedOutsideRole('supervisors_json', QueueRepository::MANAGER_ROLES);
        $moh_classes = QueueRepository::activeMohClasses();
        $ai_apps = [];
        try {
            $ai_apps = getDB()->query("SELECT id, title, app_type FROM pbx_ai_apps WHERE is_active = 1 AND app_type <> 'announcement' ORDER BY title ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
        }

        $page_title = t('queues.title');
        static::renderPage('queues/index', [
            'queues' => $queues,
            'all_agents' => $all_agents,
            'queue_agents' => $queue_agents,
            'queue_managers' => $queue_managers,
            'legacy_agents' => $legacy_agents,
            'legacy_managers' => $legacy_managers,
            'moh_classes' => $moh_classes,
            'ai_apps' => $ai_apps,
            'announcements' => IvrRepository::activeAnnouncements(),
            'survey_stats' => QueueService::surveyStats(30),
        ], ['title' => $page_title] + $notices);
    }
}
