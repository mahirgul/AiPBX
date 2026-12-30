<?php
require_once __DIR__ . '/FaxMailSettingsController.php';

/**
 * Backward-compatible entrypoint for /fax-settings.
 * Opens the unified Fax Settings page directly on the Fax Units tab.
 * Admins only.
 */
class FaxSettingsController extends FaxMailSettingsController
{
    public static function index(): void
    {
        static::requireRole('admin');
        static::renderUnified('units');
    }
}
