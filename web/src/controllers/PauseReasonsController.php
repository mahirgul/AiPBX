<?php
require_once __DIR__ . '/PauseReportController.php';

/**
 * Backward-compatible entrypoint for /pause-reasons.
 * Opens the unified tabbed Break Reports page directly on the Break Reasons tab.
 */
class PauseReasonsController extends PauseReportController
{
    public static function index(): void
    {
        static::requireLogin();
        if (!userHasRole('read_only_admin')
            && !hasModulePermission('pause_reasons', 'access')
            && !hasModulePermission('pause_reports', 'edit')) {
            static::requireRole(['admin', 'cc_manager']);
        }
        static::renderUnified('reasons');
    }
}
