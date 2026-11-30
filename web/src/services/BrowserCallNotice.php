<?php

declare(strict_types=1);

require_once __DIR__ . '/FileStorageService.php';

final class BrowserCallNotice
{
    private static float $retryAt = 0.0;

    /** @param list<array{extension: string, event: string, call_id: string}> $notices */
    public static function publish(array $notices): void
    {
        $now = microtime(true);
        if ($notices === [] || $now < self::$retryAt) {
            return;
        }
        $port = filter_var(portalEnv('CHAT_PORT', '8086'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($port === false || strlen((string) CHAT_JWT_SECRET) < 32) {
            return;
        }

        foreach (array_chunk($notices, 128) as $batch) {
            $request = curl_init("http://127.0.0.1:{$port}/api/internal/browser-call-notices");
            curl_setopt_array($request, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($batch, JSON_THROW_ON_ERROR),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-AiPBX-Internal: ' . FileStorageService::internalToken()],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => 60,
                CURLOPT_TIMEOUT_MS => 150,
            ]);
            if (curl_exec($request) === false || curl_getinfo($request, CURLINFO_RESPONSE_CODE) !== 204) {
                self::$retryAt = $now + 3.0;
                return;
            }
        }
    }
}
