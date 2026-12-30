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
        static::requireRole(['admin', 'cc_manager']);
        static::renderUnified('reasons');
    }
}
