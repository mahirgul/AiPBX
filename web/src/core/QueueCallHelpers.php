<?php

declare(strict_types=1);

/**
 * Pure L0 queue-call identifier normalizers shared by QueueReportRepository and
 * QueueStats so repositories do not depend upward on services.
 */
final class QueueCallHelpers
{
    public static function agentExt(string $agent): string
    {
        // Members are "Local/3001@from-internal-pbx/n" or named "Temsilci 3001".
        if (preg_match('#(?:Local|PJSIP)/(\d+)#', $agent, $m)) {
            return $m[1];
        }
        return preg_replace('/\D/', '', $agent) ?? '';
    }

    /** Digits only, last 10: 0532…, 90532… and +90532… are the same caller. */
    public static function normalizeNumber(string $n): string
    {
        $d = preg_replace('/\D/', '', $n) ?? '';
        return strlen($d) > 10 ? substr($d, -10) : $d;
    }
}
