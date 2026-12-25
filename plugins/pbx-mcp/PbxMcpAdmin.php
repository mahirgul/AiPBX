<?php

declare(strict_types=1);

require_once __DIR__ . '/PbxMcpServer.php';
require_once __DIR__ . '/PbxMcpAccess.php';
require_once dirname(__DIR__, 2) . '/web/src/services/ApiTokenService.php';

final class PbxMcpAdmin
{
    private const NONCE = 'pbx_mcp_create_nonce';
    private static string $newToken = '';

    public static function endpoint(): string
    {
        return rtrim(ForgotPasswordService::portalUrl(), '/') . '/api/plugins/pbx-mcp';
    }

    public static function creationNonce(): string
    {
        return $_SESSION[self::NONCE] ??= bin2hex(random_bytes(18));
    }

    public static function createdToken(): string
    {
        return self::$newToken;
    }

    public static function keys(): array
    {
        return ApiTokenService::all(PbxMcpAccess::SCOPE, PbxMcpAccess::additionalScopes());
    }

    public static function handle(string $slug, array $post): array
    {
        $csrf = $post['csrf_token'] ?? '';
        if (!is_string($csrf) || !verifyCSRFToken($csrf)) {
            return ['error' => t('common.invalid_csrf')];
        }

        return match ($post['mcp_action'] ?? null) {
            'create_key' => self::createKey($slug, $post, $csrf),
            'revoke_key' => self::notice(ApiTokenService::delete(
                (int) filter_var($post['token_id'] ?? null, FILTER_VALIDATE_INT),
                $csrf,
                PbxMcpAccess::SCOPE,
                PbxMcpAccess::additionalScopes()
            )),
            'save_key_tools' => self::notice(ApiTokenService::updateDedicatedScopes(
                (int) filter_var($post['token_id'] ?? null, FILTER_VALIDATE_INT),
                $csrf,
                PbxMcpAccess::SCOPE,
                self::postedScopes($post),
                PbxMcpAccess::additionalScopes()
            )),
            'save_tools' => self::saveTools($slug, $post['tools'] ?? []),
            'save_call_control' => self::saveCallControl($slug, $post),
            'save_proposals' => self::saveWriteMode($slug, $post['write_mode'] ?? null),
            'approve_proposal', 'reject_proposal' => self::reviewProposal($post),
            'test' => self::testConnection($slug),
            default => [],
        };
    }

    private static function createKey(string $slug, array $post, string $csrf): array
    {
        $sent = $post['creation_nonce'] ?? '';
        $nonce = $_SESSION[self::NONCE] ?? '';
        if (!is_string($sent) || $nonce === '' || !hash_equals($nonce, $sent)) {
            return ['error' => t('pbx_mcp.creation_retry')];
        }
        unset($_SESSION[self::NONCE]);
        $lifetime = $post['lifetime'] ?? '30';
        $days = in_array($lifetime, ['7', '30', '90'], true) ? (int) $lifetime : 30;
        $rawRate = filter_var($post['rate_limit'] ?? null, FILTER_VALIDATE_INT);
        $rateLimit = ($rawRate !== false) ? max(10, min(120, (int) $rawRate)) : 30;
        $result = ApiTokenService::create([
            'csrf_token' => $csrf,
            'name' => is_string($post['name'] ?? null) ? $post['name'] : '',
            'scopes' => self::postedScopes($post),
            'allowed_ips' => is_string($post['allowed_ips'] ?? null) ? $post['allowed_ips'] : '',
            'expires_at' => date('Y-m-d H:i:s', time() + 86400 * $days),
            'rate_limit_per_min' => $rateLimit,
        ], PbxMcpAccess::additionalScopes(), $slug);
        self::$newToken = (string) ($result['raw_token'] ?? '');
        if (self::$newToken !== '') {
            header('Cache-Control: no-store');
        }
        return self::notice($result);
    }

    private static function postedScopes(array $post): array
    {
        return PbxMcpAccess::scopesForSelection(
            ($post['tool_mode'] ?? '') !== 'restricted',
            is_array($post['key_tools'] ?? null) ? $post['key_tools'] : [],
            !empty($post['allow_call_control'])
        );
    }

    private static function notice(array $result): array
    {
        return empty($result['success'])
            ? ['error' => (string) ($result['error'] ?? t('common.not_found'))]
            : ['message' => (string) ($result['message'] ?? t('common.saved'))];
    }

    private static function saveTools(string $slug, mixed $submitted): array
    {
        if (!is_array($submitted)) {
            return ['error' => t('pbx_mcp.invalid_tools')];
        }
        $enabled = array_values(array_filter(array_keys(PbxMcpQueries::TOOLS), static fn(string $name): bool => in_array($name, $submitted, true)));
        PluginManager::kvSet($slug, 'configuration', 'tools', $enabled);
        writeAuditLog('plugins', 'plugin_settings', $slug, 'MCP tools enabled: ' . implode(', ', $enabled), 'update', $_SESSION['user_id'] ?? null);
        return ['message' => t('common.saved')];
    }

    private static function saveCallControl(string $slug, array $post): array
    {
        $enabledFlag = !empty($post['call_control_enabled']) ? '1' : '0';
        $allowExternalFlag = !empty($post['allow_external_call_control']) ? '1' : '0';
        $submitted = $post['call_control_tools'] ?? [];
        if (!is_array($submitted)) {
            return ['error' => t('pbx_mcp.invalid_tools')];
        }
        $tools = array_values(array_filter(
            array_keys(PbxMcpCallControl::TOOLS),
            static fn(string $name): bool => in_array($name, $submitted, true)
        ));
        PluginManager::setSetting($slug, 'call_control_enabled', $enabledFlag);
        PluginManager::setSetting($slug, 'allow_external_call_control', $allowExternalFlag);
        PluginManager::kvSet($slug, 'configuration', 'call_control_tools', $tools);
        writeAuditLog(
            'plugins',
            'plugin_settings',
            $slug,
            'MCP call control: enabled=' . $enabledFlag . ' external=' . $allowExternalFlag . ' tools=' . implode(',', $tools),
            'update',
            $_SESSION['user_id'] ?? null
        );
        return ['message' => t('common.saved')];
    }

    private static function testConnection(string $slug): array
    {
        if (!PluginManager::isEnabled($slug)) {
            return ['error' => t('pbx_mcp.test_disabled')];
        }
        $list = '{"jsonrpc":"2.0","id":1,"method":"tools/list"}';
        $curl = curl_init(self::endpoint());
        $body = '';
        $httpsPort = (int) getSystemSetting('portal_https_port', '443');
        if ($httpsPort < 1 || $httpsPort > 65535) {
            $httpsPort = 443;
        }
        $caFile = '/etc/ssl/aipbx/active.crt';
        $curlOpts = [
            CURLOPT_CONNECT_TO => ['::127.0.0.1:' . $httpsPort],
            CURLOPT_PROXY => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_POSTFIELDS => $list,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json, text/event-stream'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 4096) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if (is_readable($caFile)) {
            $curlOpts[CURLOPT_CAINFO] = $caFile;
            $curlOpts[CURLOPT_SSL_VERIFYPEER] = true;
            $curlOpts[CURLOPT_SSL_VERIFYHOST] = 0; // loopback probe uses portal domain or active self-signed cert
        } else {
            // Fallback when cert file is absent in dev/container setups: probe sends no credentials.
            $curlOpts[CURLOPT_SSL_VERIFYPEER] = false;
            $curlOpts[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        curl_setopt_array($curl, $curlOpts);
        $transport = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $reply = json_decode($body, true);
        if ($transport !== true || $status !== 401 || ($reply['error']['code'] ?? null) !== 'UNAUTHORIZED') {
            return ['error' => t('pbx_mcp.test_failed')];
        }
        [$protocolStatus, $response] = PbxMcpServer::dispatch($list, '', PbxMcpQueries::savedToolSelection());
        if ($protocolStatus !== 200 || !isset($response['result']['tools'])) {
            return ['error' => t('pbx_mcp.test_failed')];
        }
        return ['message' => sprintf(t('pbx_mcp.test_ok'), count($response['result']['tools']))];
    }

    private static function saveWriteMode(string $slug, mixed $mode): array
    {
        if (!in_array($mode, PbxMcpProposals::MODES, true)) {
            return ['error' => t('pbx_mcp.invalid_write_mode')];
        }
        PluginManager::setSetting($slug, 'write_mode', $mode);
        writeAuditLog('plugins', 'plugin_settings', $slug, 'MCP write mode: ' . $mode, 'update', $_SESSION['user_id'] ?? null);
        return ['message' => t('common.saved')];
    }

    private static function reviewProposal(array $post): array
    {
        $id = $post['proposal_id'] ?? null;
        if (!is_string($id)) {
            return ['error' => t('pbx_mcp.proposal_unavailable')];
        }
        try {
            return ['message' => PbxMcpProposals::review($id, $post['mcp_action'] === 'approve_proposal', (int) ($_SESSION['user_id'] ?? 0))];
        } catch (InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        }
    }
}
