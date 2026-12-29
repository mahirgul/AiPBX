<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/internal_dispatch.php';
require_once dirname(__DIR__) . '/MailTemplateService.php';
require_once dirname(__DIR__) . '/PrivacyService.php';
require_once __DIR__ . '/AiAppService.php';
require_once __DIR__ . '/AiGateway.php';
require_once __DIR__ . '/AiMemoryService.php';

/**
 * Shared ingestion pipeline for finished AI voice-app and built-in AI agent calls.
 *
 * Used by both `web/api/internal_dispatch.php` (`ai_request` loopback action) and
 * `web/bin/ai_request.php` (CLI hangup fallback), eliminating duplicate result
 * parsing, `ai_requests` persistence, caller memory extraction, and mail dispatch.
 */
final class AiRequestIngestService
{
    /**
     * Fetches the finished call record from the local AI daemon, persists `ai_requests`,
     * triggers caller memory extraction for built-in agents, and sends summary email.
     *
     * @param (callable(string): void)|null $logError Optional error sink (e.g. STDERR in CLI)
     */
    public static function ingestFinishedCall(
        int $appId,
        string $uuid,
        ?string $explicitKey = null,
        ?callable $logError = null
    ): void {
        $key = strtolower(trim($explicitKey !== null && $explicitKey !== '' ? $explicitKey : AiAppService::dialplanKey()));
        $app = AiAppService::get($appId);
        if ($app === null || preg_match('/^[0-9a-f]{64}$/D', $key) !== 1) {
            return;
        }

        $getCall = static function (string $path) use ($key): array {
            $ch = curl_init('http://127.0.0.1:8790' . $path . (str_contains($path, '?') ? '&' : '?') . 'key=' . $key);
            if ($ch === false) {
                return [0, ''];
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_PROXY => '',
            ]);
            $body = curl_exec($ch);
            return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), is_string($body) ? $body : ''];
        };

        $status = 0;
        $body = '';
        for ($try = 0; $try < 10; $try++) {
            [$status, $body] = $getCall('/v1/calls/' . $uuid);
            if ($status !== 404) {
                break;
            }
            usleep(500000);
        }

        $call = $status === 200 ? json_decode($body, true) : null;
        if (!is_array($call)) {
            if ($logError !== null) {
                $logError("no result for {$uuid} (HTTP {$status})");
            }
            return;
        }

        $intentId = (string) ($call['intent'] ?? '');
        $intent = null;
        $cfg = AiAppService::config($app);
        foreach ($cfg['intents'] ?? [] as $i) {
            if (($i['id'] ?? '') === $intentId) {
                $intent = $i;
            }
        }
        $builtin = ($app['app_type'] ?? '') === AiAppService::BUILTIN_AGENT;
        if ($intent === null && $builtin && $intentId !== '') {
            foreach ($cfg['transfers'] ?? [] as $t) {
                if (($t['id'] ?? '') === $intentId) {
                    $intent = ['id' => $intentId, 'name' => (string) ($t['usage'] ?? $intentId)];
                    break;
                }
            }
        }

        $transcript = PrivacyService::redactTranscriptIfEnabled(
            AiAppService::callText($call, $builtin, MailTemplateService::systemLanguage())
        );
        $caller = mb_substr((string) ($call['caller'] ?? ''), 0, 40);
        $callerName = mb_substr((string) ($call['caller_name'] ?? ''), 0, 80);
        $result = preg_replace('/[^a-z_]/', '', (string) ($call['result'] ?? '')) ?? '';
        $turns = count(array_filter(
            (array) ($call['conversation'] ?? []),
            static fn ($t) => is_array($t) && ($t['role'] ?? '') === 'caller'
        )) ?: count(array_filter(array_map('strval', (array) ($call['transcripts'] ?? []))));

        getDB()->prepare(
            'INSERT IGNORE INTO ai_requests (app_id, call_uuid, caller, caller_name, intent_id, intent_name, transcript, score, result, turns)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $appId,
            $uuid,
            $caller,
            $callerName,
            $intent ? $intentId : 'none',
            $intent['name'] ?? '',
            $transcript,
            (float) ($call['score'] ?? 0),
            substr($result, 0, 20),
            min(255, $turns),
        ]);

        if ($builtin && $caller !== '' && $transcript !== '') {
            try {
                $memLang = (string) ($cfg['stt_lang'] ?? MailTemplateService::systemLanguage());
                if (internalDispatchIsPortalUser()) {
                    if (AiMemoryService::isEnabled()) {
                        AiGateway::runAsTrustedMemory(static function () use ($caller, $transcript, $uuid, $memLang): void {
                            AiMemoryService::extractAndStore('caller', $caller, $transcript, 'ai_call:' . $uuid, $memLang);
                        });
                    }
                } else {
                    $resp = internalDispatchCall('ai_memory', [
                        'entity_type' => 'caller',
                        'entity_key' => $caller,
                        'transcript' => $transcript,
                        'source' => 'ai_call:' . $uuid,
                        'lang' => $memLang,
                    ], 30);
                    if (($resp === null || empty($resp['ok'])) && $logError !== null) {
                        $logError('memory dispatch failed');
                    }
                }
            } catch (\Throwable $e) {
                if ($logError !== null) {
                    $logError('memory extract failed: ' . $e->getMessage());
                }
            }
        }

        $to = (string) ($intent['email'] ?? '');
        if ($to === '' && $builtin) {
            $to = (string) ($cfg['summary_email'] ?? '');
        }
        if ($to === '') {
            return;
        }

        $attachments = [];
        $tmp = null;
        try {
            if (!empty($call['audio'])) {
                [$st, $wav] = $getCall('/v1/calls/' . $uuid . '/audio');
                if ($st === 200 && str_starts_with($wav, 'RIFF')) {
                    $tmp = tempnam(sys_get_temp_dir(), 'aireq');
                    if ($tmp !== false) {
                        @chmod($tmp, 0600);
                        file_put_contents($tmp, $wav);
                        $attachments[] = [
                            'path' => $tmp,
                            'name' => 'request-' . date('Ymd-His') . '.wav',
                            'type' => 'audio/wav',
                        ];
                    } else {
                        $tmp = null;
                    }
                }
            }
            $lang = MailTemplateService::systemLanguage();
            $domain = getSystemSetting('pjsip_external_domain', '') ?: portalEnv('PORTAL_DOMAIN', gethostname() ?: 'localhost');
            $res = MailTemplateService::send('ai_request', $to, $lang, [
                'request' => $intent['name'] ?? (string) $app['title'],
                'caller' => trim($callerName . ' ' . $caller),
                'caller_name' => $callerName,
                'caller_number' => $caller,
                'transcript' => $transcript !== '' ? $transcript : '—',
                'app' => (string) $app['title'],
                'date' => formatDateTime(),
                'portal_link' => 'https://' . $domain . '/ai-agent',
            ], [], $attachments);
            if (!empty($res['success'])) {
                getDB()->prepare('UPDATE ai_requests SET mail_sent = 1 WHERE call_uuid = ?')->execute([$uuid]);
            } elseif ($logError !== null) {
                $logError('mail failed: ' . ($res['error'] ?? '?'));
            }
        } finally {
            if ($tmp) {
                @unlink($tmp);
            }
        }
    }
}
