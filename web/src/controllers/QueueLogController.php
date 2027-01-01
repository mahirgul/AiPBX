<?php
require_once __DIR__ . '/QueueReportController.php';

/**
 * Backward-compatible entrypoint for /queue-logs.
 * Opens the unified Queue Report Centre directly on the Logs tab.
 */
class QueueLogController extends QueueReportController
{
    public static function index(): void
    {
        static::requireRole(['admin', 'cc_manager']);
        static::indexForDefaultTab('logs');
    }
}
