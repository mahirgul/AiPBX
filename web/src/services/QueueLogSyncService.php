<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/repositories/QueueLogRepository.php';
require_once __DIR__ . '/WebhookService.php';

/**
 * Service-layer orchestration for Asterisk queue_log synchronization and
 * webhook emission, keeping QueueLogRepository free of service dependencies.
 */
final class QueueLogSyncService
{
    public static function syncFromAsterisk(?PDO $db = null): int
    {
        return QueueLogRepository::syncFromAsterisk($db, static function (array $payload): void {
            try {
                WebhookService::emit('queue.caller_abandoned', $payload);
            } catch (\Throwable $e) {
            }
        });
    }

    public static function syncLatest(): void
    {
        try {
            self::syncFromAsterisk(getDB());
        } catch (\Throwable $e) {
            error_log('[sync_queue_logs] ' . $e->getMessage());
        }
    }
}
