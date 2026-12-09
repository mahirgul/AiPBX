<?php

declare(strict_types=1);

require_once __DIR__ . '/../services/HighAvailabilityService.php';

/**
 * /high-availability — Active/Standby clustering, replication, failover, and Floating VIP (admin only).
 */
class HighAvailabilityController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        $status = HighAvailabilityService::status();
        [$healthStatus, $healthMessage] = HighAvailabilityService::healthEvaluation($status, time());

        static::renderPage('high_availability/index', [
            'status' => $status,
            'health' => ['status' => $healthStatus, 'message' => $healthMessage],
            'log_tail' => HighAvailabilityService::logTail(),
            'sso_only' => SsoOnlyService::isActive(),
            'interfaces' => HighAvailabilityService::networkInterfaces(),
            'local_ips' => HighAvailabilityService::localIps(),
        ], ['title' => t('ha.page_title')]);
    }
}
