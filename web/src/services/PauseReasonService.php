<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/queue_helper.php';
require_once dirname(__DIR__) . '/repositories/PauseReasonRepository.php';
require_once __DIR__ . '/CcAsteriskSnapshot.php';
require_once __DIR__ . '/CcLiveSignal.php';

/**
 * Service-layer call-center pause enforcement (Asterisk unpause + live UI invalidation),
 * keeping PauseReasonRepository strictly focused on database persistence.
 */
final class PauseReasonService
{
    /**
     * Automatically unpause agents whose active break exceeded max_minutes
     * for reasons configured with auto_unpause = 1.
     */
    public static function enforceAutoUnpause(): int
    {
        $exts = PauseReasonRepository::findExpiredAutoUnpauseExtensions();
        if ($exts === []) {
            return 0;
        }
        $count = 0;
        foreach ($exts as $ext) {
            $ext = trim((string) $ext);
            if ($ext !== '') {
                QueueHelper::unpauseMember($ext);
                $count++;
            }
        }
        if ($count > 0) {
            try {
                CcAsteriskSnapshot::invalidate();
                CcLiveSignal::publish('agent-edit');
            } catch (\Throwable $e) {
            }
        }
        return $count;
    }
}
