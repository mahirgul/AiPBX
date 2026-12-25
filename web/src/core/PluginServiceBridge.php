<?php

declare(strict_types=1);

require_once __DIR__ . '/PluginSocketClient.php';

/**
 * Isolated systemd + Unix-socket service bridge for AiPBX plugins.
 *
 * Extracted from PluginManager to keep isolation manifest validation,
 * Unix-socket RPC/HTTP proxying, and aipbx-priv plugin-unit lifecycle
 * calls decoupled in a lower-triangular collaborator.
 */
final class PluginServiceBridge
{
    /**
     * @return array{runtime: string, entry: string, network: string, memory_max: string, cpu_quota: string, public_http: bool, public_ws: bool, hooks: list<string>}|null
     */
    public static function normalizeServiceConfig(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $hooksOut = [];
        foreach (is_array($raw['hooks'] ?? null) ? $raw['hooks'] : [] as $h) {
            if (is_string($h) && $h !== '') {
                $hooksOut[] = $h;
            }
        }
        return [
            'runtime'     => (string)($raw['runtime'] ?? ''),
            'entry'       => (string)($raw['entry'] ?? ''),
            'network'     => (string)($raw['network'] ?? 'none'),
            'memory_max'  => (string)($raw['memory_max'] ?? '256M'),
            'cpu_quota'   => (string)($raw['cpu_quota'] ?? '50%'),
            'public_http' => !empty($raw['public_http']),
            'public_ws'   => !empty($raw['public_ws']),
            'hooks'       => $hooksOut,
        ];
    }

    public static function eventToHookName(string $eventName): string
    {
        $parts = preg_split('/[._-]+/', $eventName) ?: [];
        $out = '';
        foreach ($parts as $part) {
            if ($part !== '') {
                $out .= ucfirst(strtolower($part));
            }
        }
        return $out !== '' ? ('on' . $out) : $eventName;
    }

    /**
     * Validate structural manifest rules for `"service"` (without requiring extracted files yet).
     *
     * @param array<string, mixed> $manifest
     */
    public static function validateServiceStructure(array $manifest): void
    {
        $service = $manifest['service'] ?? null;
        if (!is_array($service)) {
            throw new \InvalidArgumentException('plugin.json "service" must be a JSON object.');
        }

        $allowed = ['runtime', 'entry', 'network', 'memory_max', 'cpu_quota', 'public_http', 'public_ws', 'hooks'];
        $forbiddenExact = [
            'listen', 'port', 'ports', 'tls', 'ssl', 'https', 'bind',
            'bind_address', 'listen_addr', 'listen_port', 'host', 'address', 'addr', 'cert', 'key',
        ];
        foreach ($service as $k => $_val) {
            $kl = strtolower((string)$k);
            if (in_array($kl, $forbiddenExact, true)
                || str_contains($kl, 'listen')
                || str_contains($kl, 'port')
                || str_contains($kl, 'tls')
                || str_contains($kl, 'ssl')
            ) {
                throw new \InvalidArgumentException("service.{$k} is forbidden: isolated plugins listen only on their dedicated Unix socket.");
            }
            if (!in_array((string)$k, $allowed, true)) {
                throw new \InvalidArgumentException("Unknown service key: {$k}");
            }
        }

        $runtime = $service['runtime'] ?? '';
        if (!in_array($runtime, ['php', 'python', 'binary'], true)) {
            throw new \InvalidArgumentException('service.runtime must be one of: php, python, binary.');
        }

        $entry = $service['entry'] ?? '';
        if (!is_string($entry)
            || $entry === ''
            || str_starts_with($entry, '/')
            || str_starts_with($entry, '\\')
            || str_ends_with($entry, '/')
            || str_contains($entry, "\0")
            || str_contains($entry, '\\')
            || in_array('..', explode('/', $entry), true)
            || preg_match('/^[A-Za-z0-9._\/-]{1,200}$/', $entry) !== 1
        ) {
            throw new \InvalidArgumentException('service.entry must be a safe relative path inside the plugin directory.');
        }

        $network = $service['network'] ?? 'none';
        if (!in_array($network, ['none', 'loopback', 'outbound', 'outbound_public'], true)) {
            throw new \InvalidArgumentException('service.network must be none, loopback, outbound, or outbound_public.');
        }

        if (array_key_exists('memory_max', $service)) {
            $mem = $service['memory_max'];
            if (!is_string($mem) || preg_match('/^[0-9]{1,5}[KMG]$/', $mem) !== 1 || (int)substr($mem, 0, -1) <= 0) {
                throw new \InvalidArgumentException('service.memory_max must match ^[0-9]{1,5}[KMG]$ (e.g. 256M).');
            }
        }

        if (array_key_exists('cpu_quota', $service)) {
            $cpu = $service['cpu_quota'];
            if (!is_string($cpu) || preg_match('/^[0-9]{1,3}%$/', $cpu) !== 1 || (int)substr($cpu, 0, -1) <= 0) {
                throw new \InvalidArgumentException('service.cpu_quota must match ^[0-9]{1,3}%$ (e.g. 50%).');
            }
        }

        if (array_key_exists('public_http', $service) && !is_bool($service['public_http'])) {
            throw new \InvalidArgumentException('service.public_http must be a boolean.');
        }

        if (array_key_exists('public_ws', $service) && !is_bool($service['public_ws'])) {
            throw new \InvalidArgumentException('service.public_ws must be a boolean.');
        }

        if (array_key_exists('hooks', $service)) {
            if (!is_array($service['hooks'])) {
                throw new \InvalidArgumentException('service.hooks must be a list of hook names.');
            }
            foreach ($service['hooks'] as $h) {
                if (!is_string($h) || preg_match('/^[A-Za-z0-9_.:*-]{1,64}$/', $h) !== 1) {
                    throw new \InvalidArgumentException('service.hooks entries must be valid hook names.');
                }
            }
        }
    }

    /**
     * Validate `"service"` manifest and verify `entry` exists strictly inside `$pluginDir`.
     *
     * @param array<string, mixed> $manifest
     */
    public static function validateServiceManifest(array $manifest, string $pluginDir): void
    {
        self::validateServiceStructure($manifest);
        if ($pluginDir === '' || !is_dir($pluginDir)) {
            throw new \InvalidArgumentException('Plugin directory is missing.');
        }
        $baseReal = realpath($pluginDir);
        if ($baseReal === false) {
            throw new \InvalidArgumentException('Plugin directory could not be resolved.');
        }
        $entry = (string)$manifest['service']['entry'];
        $entryPath = $baseReal . DIRECTORY_SEPARATOR . $entry;
        if (is_link($entryPath)) {
            throw new \InvalidArgumentException('service.entry must not be a symlink.');
        }
        $entryReal = realpath($entryPath);
        if ($entryReal === false || $entryReal === $baseReal || !str_starts_with($entryReal, $baseReal . DIRECTORY_SEPARATOR) || !is_file($entryReal)) {
            throw new \InvalidArgumentException("service.entry file not found inside plugin directory: {$entry}");
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function callServiceHook(
        PluginSocketClient $client,
        string $slug,
        string $hookName,
        array $payload = [],
        int $timeoutMs = 15000
    ): array {
        $res = $client->callHook($slug, $hookName, $payload, $timeoutMs);
        if (!$res['ok']) {
            $detail = $res['error'] !== '' ? $res['error'] : ('HTTP ' . $res['status']);
            throw new \RuntimeException("Isolated plugin service '{$slug}' hook '{$hookName}' failed: {$detail}");
        }
        return $res['json'] ?? [];
    }

    /**
     * @param array<string, mixed> $plugin
     * @return array<string, mixed>
     */
    public static function serviceStatus(PluginSocketClient $client, string $slug, array $plugin): array
    {
        $svc = $plugin['service'];
        $unitState = [
            'slug'               => $slug,
            'unit'               => "aipbx-plugin-{$slug}.service",
            'unit_installed'     => false,
            'enabled'            => false,
            'active_state'       => 'inactive',
            'sub_state'          => 'dead',
            'main_pid'           => 0,
            'memory_current'     => null,
            'socket_path'        => PluginSocketClient::DEFAULT_SOCKET_DIR . "/{$slug}/plugin.sock",
            'socket_exists'      => false,
            'apache_conf_exists' => false,
        ];

        $res = self::runPluginUnitPriv(['status', $slug]);
        if ($res['success'] && $res['output'] !== '') {
            $decoded = json_decode($res['output'], true);
            if (is_array($decoded)) {
                $unitState = array_merge($unitState, $decoded);
            }
        } else {
            $unitState['socket_exists'] = $client->socketExists($slug);
        }

        $healthOk = false;
        if (!empty($unitState['socket_exists'])) {
            $health = $client->health($slug, 1000);
            $healthOk = $health['ok'];
        }

        return [
            'isolated'           => true,
            'plugin_enabled'     => !empty($plugin['enabled']),
            'runtime'            => $svc['runtime'],
            'entry'              => $svc['entry'],
            'network'            => $svc['network'],
            'memory_max'         => $svc['memory_max'],
            'cpu_quota'          => $svc['cpu_quota'],
            'public_http'        => !empty($svc['public_http']),
            'public_ws'          => !empty($svc['public_ws']),
            'hooks'              => $svc['hooks'],
            'unit'               => (string)$unitState['unit'],
            'unit_installed'     => !empty($unitState['unit_installed']),
            'unit_enabled'       => !empty($unitState['enabled']),
            'active_state'       => (string)$unitState['active_state'],
            'sub_state'          => (string)$unitState['sub_state'],
            'main_pid'           => (int)$unitState['main_pid'],
            'memory_current'     => $unitState['memory_current'],
            'socket_path'        => (string)$unitState['socket_path'],
            'socket_exists'      => !empty($unitState['socket_exists']),
            'health_ok'          => $healthOk,
            'apache_conf_exists' => !empty($unitState['apache_conf_exists']),
            'status_error'       => $res['success'] ? '' : $res['output'],
        ];
    }

    /**
     * @return array{success: bool, logs: string, error: string}
     */
    public static function serviceLogs(string $slug, int $lines = 100): array
    {
        $bounded = max(10, min(500, $lines));
        $res = self::runPluginUnitPriv(['logs', $slug, (string)$bounded]);
        return [
            'success' => $res['success'],
            'logs'    => $res['success'] ? $res['output'] : '',
            'error'   => $res['success'] ? '' : $res['output'],
        ];
    }

    public static function denyProxyHttp(): void
    {
        http_response_code(403);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['success' => false, 'error' => 'Forbidden']);
    }

    /**
     * @param callable(): void $onSuccess
     * @param callable(\Throwable): void $onError
     */
    public static function proxyServiceHttp(
        PluginSocketClient $client,
        string $slug,
        string $subPath,
        callable $onSuccess,
        callable $onError
    ): void {
        if (str_contains($subPath, "\0") || str_contains($subPath, "\r") || str_contains($subPath, "\n") || str_contains($subPath, '\\')) {
            self::denyProxyHttp();
            return;
        }
        $decodedSubPath = rawurldecode($subPath);
        if (str_contains($decodedSubPath, "\0") || str_contains($decodedSubPath, "\r") || str_contains($decodedSubPath, "\n") || str_contains($decodedSubPath, '\\')) {
            self::denyProxyHttp();
            return;
        }
        $cleanSegments = [];
        foreach (explode('/', ltrim($subPath, '/')) as $rawSeg) {
            $decSeg = rawurldecode($rawSeg);
            if ($decSeg === '' || $decSeg === '.') {
                continue;
            }
            if ($decSeg === '..' || str_contains($decSeg, '/')) {
                self::denyProxyHttp();
                return;
            }
            $cleanSegments[] = $rawSeg;
        }
        $normalizedPath = implode('/', $cleanSegments);
        if (preg_match('/^\/?(?:hook|healthz)(?:\/|$)/i', rawurldecode($normalizedPath)) === 1) {
            self::denyProxyHttp();
            return;
        }

        try {
            $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            $qs = str_replace(["\r", "\n", "\0"], '', (string)($_SERVER['QUERY_STRING'] ?? ''));
            $targetPath = '/' . $normalizedPath;
            if ($qs !== '') {
                $targetPath .= '?' . $qs;
            }
            $maxReqBody = 20971520; // 20 MiB cap matching runner limit
            $rawBody = @file_get_contents('php://input', false, null, 0, $maxReqBody + 1);
            if (is_string($rawBody) && strlen($rawBody) > $maxReqBody) {
                http_response_code(413);
                if (!headers_sent()) {
                    header('Content-Type: application/json; charset=utf-8');
                }
                echo json_encode(['success' => false, 'error' => 'Payload too large']);
                return;
            }
            $forwardHeaders = ['X-AiPBX-Public-Proxy' => '1'];
            if (!empty($_SERVER['CONTENT_TYPE'])) {
                $ct = str_replace(["\r", "\n", "\0"], '', (string)$_SERVER['CONTENT_TYPE']);
                if ($ct !== '') {
                    $forwardHeaders['Content-Type'] = $ct;
                }
            }
            if (!empty($_SERVER['HTTP_ACCEPT'])) {
                $acc = str_replace(["\r", "\n", "\0"], '', (string)$_SERVER['HTTP_ACCEPT']);
                if ($acc !== '') {
                    $forwardHeaders['Accept'] = $acc;
                }
            }
            $res = $client->request(
                $slug,
                $method,
                $targetPath,
                null,
                5000,
                is_string($rawBody) && $rawBody !== '' ? $rawBody : null,
                $forwardHeaders
            );
            if ($res['status'] === 0) {
                throw new \RuntimeException($res['error'] !== '' ? $res['error'] : 'Plugin service unavailable');
            }
            http_response_code($res['status']);
            if (!headers_sent()) {
                // Sandbox all public responses from isolated plugins so they can never execute JS on the portal origin.
                header("Content-Security-Policy: default-src 'none'; sandbox");
                header('X-Content-Type-Options: nosniff');
                $respCt = str_replace(["\r", "\n", "\0"], '', (string)($res['headers']['content-type'] ?? ''));
                $mediaType = strtolower(trim(explode(';', $respCt, 2)[0]));
                $safeTypes = ['application/json', 'text/plain', 'application/xml', 'text/xml', 'application/octet-stream'];
                if ($respCt !== '' && in_array($mediaType, $safeTypes, true)) {
                    header('Content-Type: ' . $respCt);
                } else {
                    header('Content-Type: application/octet-stream');
                    header('Content-Disposition: attachment; filename="response.bin"');
                }
            }
            echo $res['body'];
            if ($res['status'] < 500) {
                $onSuccess();
            }
        } catch (\Throwable $e) {
            $onError($e);
            http_response_code(502);
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
                header('X-Content-Type-Options: nosniff');
            }
            echo json_encode(['success' => false, 'error' => 'Isolated plugin service error']);
        }
    }

    public static function runServiceLifecycleCommand(string $slug, string $op): void
    {
        $res = self::runPluginUnitPriv([$op, $slug]);
        if (!$res['success']) {
            throw new \RuntimeException("Plugin isolation operation '{$op}' failed for {$slug}: " . $res['output']);
        }
    }

    /**
     * @param list<string> $args
     * @return array{success: bool, output: string}
     */
    public static function runPluginUnitPriv(array $args): array
    {
        if (isset($args[1]) && preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/', (string)$args[1]) !== 1) {
            throw new \InvalidArgumentException('Invalid plugin slug');
        }
        require_once __DIR__ . '/../priv_helper.php';
        if (\PrivHelper::$fake !== null) {
            return \PrivHelper::run(array_merge(['plugin-unit'], $args));
        }
        if (getenv('DB_NAME') === 'asterisk_test') {
            return ['success' => true, 'output' => ''];
        }
        return \PrivHelper::run(array_merge(['plugin-unit'], $args));
    }
}
