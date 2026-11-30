<?php

declare(strict_types=1);

final class CcLiveSignal
{
    public static function ticket(int $userId): string
    {
        $key = (string) CHAT_JWT_SECRET;
        if ($userId <= 0 || strlen($key) < 32) {
            return '';
        }
        $claim = $userId . '.' . (time() + 600);
        return $claim . '.' . hash_hmac('sha256', 'cc-live:' . $claim, $key);
    }

    public static function affectsCallCenter(string $event): bool
    {
        return str_starts_with($event, 'QueueMember') || in_array($event, [
            'QueueCallerJoin', 'QueueCallerLeave', 'QueueCallerAbandon',
            'AgentCalled', 'AgentConnect', 'AgentComplete', 'AgentRingNoAnswer',
            'Newchannel', 'Newstate', 'Hangup', 'BridgeEnter', 'BridgeLeave',
            'DialBegin', 'DialEnd', 'ContactStatus', 'DeviceStateChange', 'ExtensionStatus',
        ], true);
    }

    public static function affectsAgentBreak(string $event): bool
    {
        return in_array($event, ['QueueMemberPause', 'QueueMemberAdded', 'QueueMemberRemoved', 'QueueReload'], true);
    }

    /** A failed local push never delays the webhook worker by more than 150 ms. */
    public static function publish(string $event): bool
    {
        $key = (string) CHAT_JWT_SECRET;
        $port = filter_var(portalEnv('CHAT_PORT', '8086'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if (strlen($key) < 32 || $port === false) {
            return false;
        }
        require_once __DIR__ . '/FileStorageService.php';
        $request = curl_init("http://127.0.0.1:{$port}/api/internal/cc-live");
        curl_setopt_array($request, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => '',
            CURLOPT_HTTPHEADER => ['X-AiPBX-Internal: ' . FileStorageService::internalToken(), 'X-AiPBX-CC-Event: ' . $event],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 60,
            CURLOPT_TIMEOUT_MS => 150,
        ]);
        return curl_exec($request) !== false && curl_getinfo($request, CURLINFO_RESPONSE_CODE) === 204;
    }
}
