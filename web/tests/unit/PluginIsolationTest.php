<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';
require_once dirname(__DIR__, 2) . '/src/priv_helper.php';
require_once dirname(__DIR__, 2) . '/src/core/PluginSocketClient.php';
require_once dirname(__DIR__, 2) . '/src/core/PluginManager.php';

final class PluginIsolationTest extends TestCase
{
    private string $tmpRoot = '';
    /** @var list<resource> */
    private array $procs = [];
    /** @var string|false */
    private $prevCustomPluginsDir = false;

    protected function setUp(): void
    {
        $this->prevCustomPluginsDir = getenv('AIPBX_CUSTOM_PLUGINS_DIR');
        $_SESSION['user_id'] = 1;
        $_SESSION['username'] = 'admin';
        $_SESSION['role'] = 'admin';
        $_SESSION['csrf_token'] = 'test-csrf-token';
        $this->tmpRoot = sys_get_temp_dir() . '/aipbx-iso-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpRoot, 0750, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->procs as $proc) {
            if (is_resource($proc)) {
                @proc_terminate($proc, 15);
                $deadline = microtime(true) + 2.0;
                while (microtime(true) < $deadline && (proc_get_status($proc)['running'] ?? false)) {
                    usleep(20000);
                }
                if (proc_get_status($proc)['running'] ?? false) {
                    @proc_terminate($proc, 9);
                }
                @proc_close($proc);
            }
        }
        $this->procs = [];
        PluginManager::$socketClient = null;
        PrivHelper::$fake = null;
        if ($this->prevCustomPluginsDir === false || $this->prevCustomPluginsDir === '') {
            putenv('AIPBX_CUSTOM_PLUGINS_DIR');
        } else {
            putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $this->prevCustomPluginsDir);
        }
        PluginManager::resetCache();
        try {
            $db = getDB();
            foreach (['iso-sample', 'hybrid-sample', 'ms-teams'] as $cleanupSlug) {
                $db->prepare('DELETE FROM sys_plugins WHERE slug = ?')->execute([$cleanupSlug]);
                $db->prepare('DELETE FROM sys_plugin_settings WHERE plugin_slug = ?')->execute([$cleanupSlug]);
                $db->prepare('DELETE FROM sys_plugin_kv WHERE plugin_slug = ?')->execute([$cleanupSlug]);
            }
            $db->exec("DELETE FROM sys_settings WHERE setting_key LIKE 'teams_%'");
        } catch (\Throwable $e) {
        }
        $this->removeDir($this->tmpRoot);
    }

    private function removeDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $p = $dir . '/' . $entry;
            if (is_dir($p) && !is_link($p)) {
                $this->removeDir($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($dir);
    }

    /**
     * @return array{run_dir: string, token_dir: string, wrong_dir: string, sock: string}
     */
    private function startTempRunner(string $slug, string $entryCode): array
    {
        $runDir = $this->tmpRoot . '/run';
        $tokenDir = $this->tmpRoot . '/etc';
        $wrongDir = $this->tmpRoot . '/wrong';
        mkdir($runDir . '/' . $slug, 0750, true);
        mkdir($tokenDir . '/' . $slug, 0750, true);
        mkdir($wrongDir . '/' . $slug, 0750, true);

        $token = bin2hex(random_bytes(32));
        $tokenFile = $tokenDir . '/' . $slug . '/api_token';
        file_put_contents($tokenFile, $token);
        chmod($tokenFile, 0640);

        $wrongTokenFile = $wrongDir . '/' . $slug . '/api_token';
        file_put_contents($wrongTokenFile, bin2hex(random_bytes(32)));
        chmod($wrongTokenFile, 0640);

        $entryFile = $this->tmpRoot . '/' . $slug . '-entry.php';
        file_put_contents($entryFile, $entryCode);

        $sockPath = $runDir . '/' . $slug . '/plugin.sock';
        $runner = dirname(__DIR__, 2) . '/bin/plugin_service_runner.php';
        // Array form: no intermediate `sh -c`, so proc_terminate() in tearDown()
        // reaches the runner itself instead of leaving it orphaned (an orphaned
        // runner kept the test output pipe open and the suite looked hung).
        $cmd = [
            PHP_BINARY,
            $runner,
            '--plugin=' . $slug,
            '--entry=' . $entryFile,
            '--socket=' . $sockPath,
            '--token-file=' . $tokenFile,
        ];
        $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        $this->procs[] = $proc;
        foreach ($pipes as $p) {
            if (is_resource($p)) {
                fclose($p);
            }
        }

        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            if (file_exists($sockPath)) {
                break;
            }
            usleep(50000);
        }
        $this->assertFileExists($sockPath, 'Unix socket runner did not bind within timeout');

        return [
            'run_dir'   => $runDir,
            'token_dir' => $tokenDir,
            'wrong_dir' => $wrongDir,
            'sock'      => $sockPath,
        ];
    }

    public function testSocketRunnerAndClientRoundtripAndAuthRejection(): void
    {
        $env = $this->startTempRunner('test-iso', <<<'PHP'
<?php
return [
    'hooks' => [
        'onCallEnded' => static function (array $payload, array $ctx): array {
            return [
                'ok'      => true,
                'handled' => 'onCallEnded',
                'slug'    => $ctx['slug'],
                'call_id' => $payload['call_id'] ?? ($payload['envelope']['data']['uniqueid'] ?? null),
            ];
        },
    ],
    'http' => [
        '/hello' => static function (array $req): array {
            return [
                'status' => 200,
                'body'   => ['hello' => $req['query']['name'] ?? 'world'],
            ];
        },
        'POST /echo' => static function (array $req): array {
            return ['ok' => true, 'echo' => $req['json']];
        },
    ],
];
PHP);

        $client = new PluginSocketClient($env['run_dir'], $env['token_dir']);
        $this->assertTrue($client->socketExists('test-iso'));

        $health = $client->health('test-iso');
        $this->assertTrue($health['ok'], $health['error']);
        $this->assertSame(200, $health['status']);
        $this->assertSame('test-iso', $health['json']['slug'] ?? null);

        $hookRes = $client->callHook('test-iso', 'onCallEnded', ['call_id' => 'abc-123']);
        $this->assertTrue($hookRes['ok'], $hookRes['error']);
        $this->assertSame(200, $hookRes['status']);
        $this->assertSame('onCallEnded', $hookRes['json']['handled'] ?? null);
        $this->assertSame('abc-123', $hookRes['json']['call_id'] ?? null);

        // Dotted event name maps cleanly to onCallEnded
        $dotRes = $client->callHook('test-iso', 'call.ended', ['call_id' => 'dot-456']);
        $this->assertTrue($dotRes['ok'], $dotRes['error']);
        $this->assertSame('onCallEnded', $dotRes['json']['handled'] ?? null);
        $this->assertSame('dot-456', $dotRes['json']['call_id'] ?? null);

        $httpGet = $client->request('test-iso', 'GET', '/hello?name=AiPBX');
        $this->assertTrue($httpGet['ok'], $httpGet['error']);
        $this->assertSame('AiPBX', $httpGet['json']['hello'] ?? null);

        $httpPost = $client->request('test-iso', 'POST', '/echo', ['msg' => 'ping']);
        $this->assertTrue($httpPost['ok'], $httpPost['error']);
        $this->assertSame('ping', $httpPost['json']['echo']['msg'] ?? null);

        $notFound = $client->request('test-iso', 'GET', '/missing');
        $this->assertFalse($notFound['ok']);
        $this->assertSame(404, $notFound['status']);

        // Wrong token must be rejected with 401 Unauthorized
        $badClient = new PluginSocketClient($env['run_dir'], $env['wrong_dir']);
        $badHealth = $badClient->health('test-iso');
        $this->assertFalse($badHealth['ok']);
        $this->assertSame(401, $badHealth['status']);

        $badHook = $badClient->callHook('test-iso', 'onCallEnded', ['call_id' => 'evil']);
        $this->assertFalse($badHook['ok']);
        $this->assertSame(401, $badHook['status']);

        // Missing socket returns ok=false without throwing
        $missing = $client->health('missing-plugin');
        $this->assertFalse($missing['ok']);
        $this->assertSame(0, $missing['status']);

        // Socket permissions are 0660 (never world-accessible)
        clearstatcache(true, $env['sock']);
        $perms = fileperms($env['sock']) & 0777;
        $this->assertSame(0660, $perms);

        // Public proxy header cannot invoke internal /hook/* routes
        $proxyHook = $client->request('test-iso', 'POST', '/hook/onCallEnded', ['call_id' => 'x'], 3000, null, [
            'X-AiPBX-Public-Proxy' => '1',
        ]);
        $this->assertFalse($proxyHook['ok']);
        $this->assertSame(403, $proxyHook['status']);
        $this->assertSame('Forbidden on public proxy', $proxyHook['json']['error'] ?? null);
    }

    public function testRunnerRedactsUnhandledErrorsAndSchemaParserBlocksBypasses(): void
    {
        $env = $this->startTempRunner('err-iso', <<<'PHP'
<?php
return [
    'http' => [
        '/boom' => static function (): array {
            throw new \RuntimeException('sensitive-internal-secret-999');
        },
    ],
];
PHP);
        $client = new PluginSocketClient($env['run_dir'], $env['token_dir']);
        $res = $client->request('err-iso', 'GET', '/boom');
        $this->assertFalse($res['ok']);
        $this->assertSame(500, $res['status']);
        $this->assertSame('Internal plugin error', $res['json']['error'] ?? null);
        $this->assertStringNotContainsString('sensitive-internal-secret-999', $res['body']);

        // Valid CREATE TABLE with comment-like tokens inside single-quoted DEFAULT passes
        $valid = PluginManager::parseAndValidatePluginSchemaSql(
            "CREATE TABLE IF NOT EXISTS `plg_safe_test` (id INT PRIMARY KEY, tag VARCHAR(32) NOT NULL DEFAULT '--#ok') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4; -- trailing comment\n"
        );
        $this->assertCount(1, $valid);
        $this->assertSame('plg_safe_test', $valid[0]['table']);

        $malicious = [
            "CREATE TABLE plg_evil (id INT) AS SELECT * FROM sys_users;",
            "CREATE TABLE plg_evil (id INT) -- inline\n SELECT 1;",
            "CREATE TABLE plg_evil (id INT) # inline\n LIKE sys_users;",
            "CREATE TABLE plg_evil (id INT) /*!50000 DROP TABLE sys_users */;",
            "CREATE TABLE plg_evil (id INT) DATA DIRECTORY='/var/lib/mysql';",
            "CREATE TABLE plg_evil (id INT REFERENCES sys_users(id));",
            "CREATE TABLE plg_evil (id INT, x INT GENERATED ALWAYS AS (1));",
            "CREATE TABLE plg_evil (id INT) /* ' */ UNION SELECT 1;",
        ];
        foreach ($malicious as $sql) {
            $threw = false;
            try {
                PluginManager::parseAndValidatePluginSchemaSql($sql);
            } catch (\Exception $e) {
                $threw = true;
            }
            $this->assertTrue($threw, 'Expected schema rejection for: ' . $sql);
        }
    }

    public function testPluginManagerServiceVsLegacyDetectionAndLifecycle(): void
    {
        $customDir = $this->tmpRoot . '/custom-plugins';
        $isoDir = $customDir . '/iso-sample';
        $legacyDir = $customDir . '/legacy-sample';
        mkdir($isoDir, 0750, true);
        mkdir($legacyDir, 0750, true);

        file_put_contents($isoDir . '/service.php', <<<'PHP'
<?php
return [
    'hooks' => [
        'onCallEnded' => static function (array $payload): array {
            return ['ok' => true, 'received_event' => $payload['event'] ?? 'direct'];
        },
    ],
];
PHP);
        file_put_contents($isoDir . '/plugin.json', json_encode([
            'slug'    => 'iso-sample',
            'name'    => 'Isolated Sample Plugin',
            'version' => '1.0.0',
            'author'  => 'Test Author',
            'type'    => 'community',
            'service' => [
                'runtime'     => 'php',
                'entry'       => 'service.php',
                'network'     => 'none',
                'memory_max'  => '128M',
                'cpu_quota'   => '25%',
                'public_http' => true,
                'hooks'       => ['onCallEnded'],
            ],
        ], JSON_PRETTY_PRINT));

        file_put_contents($legacyDir . '/plugin.json', json_encode([
            'slug'    => 'legacy-sample',
            'name'    => 'Legacy Sample Plugin',
            'version' => '1.0.0',
            'author'  => 'Test Author',
            'type'    => 'community',
        ], JSON_PRETTY_PRINT));

        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $customDir);
        PluginManager::resetCache();

        $isoMeta = PluginManager::getPlugin('iso-sample');
        $legacyMeta = PluginManager::getPlugin('legacy-sample');
        $this->assertNotNull($isoMeta);
        $this->assertNotNull($legacyMeta);
        $this->assertTrue($isoMeta['is_isolated']);
        $this->assertSame('/plugins/iso-sample', $isoMeta['settings_url']);
        $this->assertSame('php', $isoMeta['service']['runtime']);
        $this->assertFalse($legacyMeta['is_isolated']);
        $this->assertNull($legacyMeta['service']);

        // Validate rejection of forbidden port/tls/traversal keys in service block
        foreach (['port', 'listen', 'tls', 'ssl'] as $badKey) {
            $threw = false;
            try {
                PluginManager::validateServiceManifest([
                    'slug' => 'iso-sample',
                    'service' => ['runtime' => 'php', 'entry' => 'service.php', $badKey => 8443],
                ], $isoDir);
            } catch (\InvalidArgumentException $e) {
                $threw = true;
            }
            $this->assertTrue($threw, "Expected rejection for forbidden key {$badKey}");
        }

        PluginManager::validateServiceStructure([
            'slug' => 'iso-cloud',
            'service' => ['runtime' => 'php', 'entry' => 'service/runner.php', 'network' => 'outbound_public'],
        ]);

        $privCalls = [];
        PrivHelper::$fake = static function (array $args) use (&$privCalls): array {
            $privCalls[] = $args;
            if (($args[0] ?? '') === 'plugin-unit' && ($args[1] ?? '') === 'status') {
                return ['success' => true, 'output' => json_encode([
                    'slug'               => $args[2],
                    'unit'               => 'aipbx-plugin-' . $args[2] . '.service',
                    'unit_installed'     => true,
                    'enabled'            => true,
                    'active_state'       => 'active',
                    'sub_state'          => 'running',
                    'main_pid'           => 999,
                    'socket_exists'      => true,
                    'apache_conf_exists' => true,
                ])];
            }
            return ['success' => true, 'output' => 'ok'];
        };

        $en = PluginManager::enable('iso-sample', 'test-csrf-token');
        $this->assertTrue($en['success'], (string)($en['error'] ?? ''));
        $this->assertContains(['plugin-unit', 'enable', 'iso-sample'], $privCalls);

        // Subscribed via service.hooks ["onCallEnded"]
        $this->assertContains('iso-sample', PluginManager::pluginsSubscribedToEvent('call.ended'));

        // Wire temp Unix socket runner to verify PluginManager hook dispatch over socket
        $env = $this->startTempRunner('iso-sample', (string)file_get_contents($isoDir . '/service.php'));
        PluginManager::$socketClient = new PluginSocketClient($env['run_dir'], $env['token_dir']);

        $dispatch = PluginManager::dispatchHook('iso-sample', 'onCallEnded', ['call_id' => 'c-1']);
        $this->assertTrue($dispatch['ok'], $dispatch['error']);

        // deliverEventToPlugin must run cleanly over Unix socket without events/handler.php
        PluginManager::deliverEventToPlugin('iso-sample', 'call.ended', [
            'event' => 'call.ended',
            'data'  => ['uniqueid' => 'u-99'],
        ]);

        $status = PluginManager::serviceStatus('iso-sample');
        $this->assertTrue($status['isolated']);
        $this->assertSame('active', $status['active_state']);
        $this->assertTrue($status['health_ok']);

        $dis = PluginManager::disable('iso-sample', 'test-csrf-token');
        $this->assertTrue($dis['success']);
        $this->assertContains(['plugin-unit', 'disable', 'iso-sample'], $privCalls);

        $un = PluginManager::uninstall('iso-sample', 'test-csrf-token');
        $this->assertTrue($un['success']);
        $this->assertContains(['plugin-unit', 'remove', 'iso-sample'], $privCalls);
    }

    public function testHybridSidecarDispatchLargeWriteLoopAndMsTeamsRunner(): void
    {
        require_once dirname(__DIR__, 2) . '/src/services/MsTeamsService.php';
        require_once dirname(__DIR__, 2) . '/src/repositories/MsTeamsRepository.php';

        // 1. Large (>512 KB) Unix-socket payload & response roundtrip verifies runner write loop
        $largeCode = <<<'PHP'
<?php
return [
    'hooks' => [
        'echoBig' => static function (array $payload): array {
            $data = (string)($payload['blob'] ?? '');
            return ['ok' => true, 'len' => strlen($data), 'blob' => strrev($data)];
        },
    ],
];
PHP;
        $bigEnv = $this->startTempRunner('big-echo', $largeCode);
        $bigClient = new PluginSocketClient($bigEnv['run_dir'], $bigEnv['token_dir']);
        $blob = str_repeat('AiPBX-0123456789', 40000); // 640,000 bytes (> kernel SO_SNDBUF)
        $bigRes = $bigClient->callHook('big-echo', 'echoBig', ['blob' => $blob], 10000);
        $this->assertTrue($bigRes['ok'], $bigRes['error']);
        $this->assertSame(strlen($blob), $bigRes['json']['len'] ?? 0);
        $this->assertSame(strrev($blob), $bigRes['json']['blob'] ?? '');

        // 2. Hybrid/sidecar plugin keeps DB/PHP event+worker+public handlers while calling service hook
        $customDir = $this->tmpRoot . '/hybrid-plugins';
        $hybDir = $customDir . '/hybrid-sample';
        mkdir($hybDir . '/events', 0750, true);
        mkdir($hybDir . '/worker', 0750, true);
        mkdir($hybDir . '/public', 0750, true);
        mkdir($hybDir . '/service', 0750, true);

        $markerFile = $this->tmpRoot . '/hybrid-markers.json';
        file_put_contents($markerFile, json_encode([]));

        $serviceCode = <<<'PHP'
<?php
return [
    'hooks' => [
        'httpRequest' => static function (array $payload): array {
            return ['ok' => true, 'sandbox_echo' => (string)($payload['url'] ?? '')];
        },
    ],
];
PHP;
        file_put_contents($hybDir . '/service/runner.php', $serviceCode);
        file_put_contents($hybDir . '/events/handler.php', "<?php\nreturn static function (string \$ev, array \$env, array \$cfg) {\n"
            . "  \$m = json_decode((string)file_get_contents(" . var_export($markerFile, true) . "), true) ?: [];\n"
            . "  if (PluginManager::isServiceEnforced('hybrid-sample')) {\n"
            . "    \$svc = PluginManager::callServiceHook('hybrid-sample', 'httpRequest', ['url' => 'https://example.test/' . \$ev]);\n"
            . "    \$m['event'] = \$svc['sandbox_echo'] ?? '';\n"
            . "  }\n"
            . "  file_put_contents(" . var_export($markerFile, true) . ", json_encode(\$m));\n"
            . "};\n");
        file_put_contents($hybDir . '/worker/tick.php', "<?php\nreturn static function (string \$slug, array \$cfg) {\n"
            . "  \$m = json_decode((string)file_get_contents(" . var_export($markerFile, true) . "), true) ?: [];\n"
            . "  if (PluginManager::isServiceEnforced('hybrid-sample')) {\n"
            . "    \$svc = PluginManager::callServiceHook('hybrid-sample', 'httpRequest', ['url' => 'https://example.test/worker']);\n"
            . "    \$m['worker'] = \$svc['sandbox_echo'] ?? '';\n"
            . "  }\n"
            . "  file_put_contents(" . var_export($markerFile, true) . ", json_encode(\$m));\n"
            . "};\n");
        file_put_contents($hybDir . '/public/handler.php', "<?php\nreturn static function (string \$subPath, array \$cfg) {\n"
            . "  echo 'hybrid-public:' . \$subPath;\n"
            . "};\n");
        file_put_contents($hybDir . '/plugin.json', json_encode([
            'slug'    => 'hybrid-sample',
            'name'    => 'Hybrid Sample Plugin',
            'version' => '1.0.0',
            'author'  => 'Test Author',
            'type'    => 'community',
            'service' => [
                'runtime'     => 'php',
                'entry'       => 'service/runner.php',
                'network'     => 'outbound',
                'memory_max'  => '128M',
                'cpu_quota'   => '25%',
                'public_http' => false,
                'hooks'       => ['httpRequest'],
            ],
            'hooks' => [
                'events'           => ['call.completed'],
                'worker'           => true,
                'public_endpoints' => true,
            ],
        ], JSON_PRETTY_PRINT));

        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $customDir);
        PluginManager::resetCache();
        PrivHelper::$fake = static fn(array $args): array => ['success' => true, 'output' => 'ok'];

        $hybEnable = PluginManager::enable('hybrid-sample', 'test-csrf-token');
        $this->assertTrue($hybEnable['success'], (string)($hybEnable['error'] ?? ''));

        $hybEnv = $this->startTempRunner('hybrid-sample', $serviceCode);
        PluginManager::$socketClient = new PluginSocketClient($hybEnv['run_dir'], $hybEnv['token_dir']);
        $this->assertTrue(PluginManager::isServiceEnforced('hybrid-sample'));

        PluginManager::deliverEventToPlugin('hybrid-sample', 'call.completed', ['data' => []]);
        PluginManager::tickAllEnabledWorkers();

        $markers = json_decode((string)file_get_contents($markerFile), true);
        $this->assertSame('https://example.test/call.completed', $markers['event'] ?? null);
        $this->assertSame('https://example.test/worker', $markers['worker'] ?? null);

        ob_start();
        PluginManager::servePublicEndpoint('hybrid-sample', 'webhook');
        $pubOut = (string)ob_get_clean();
        $this->assertSame('hybrid-public:webhook', $pubOut);

        // 3. Official ms-teams isolated runner verification
        $teamsMeta = PluginManager::getPlugin('ms-teams');
        $this->assertNotNull($teamsMeta);
        $this->assertTrue($teamsMeta['is_isolated']);

        $teamsEnable = PluginManager::enable('ms-teams', 'test-csrf-token');
        $this->assertTrue($teamsEnable['success'], (string)($teamsEnable['error'] ?? ''));

        $teamsRunnerCode = (string)file_get_contents(dirname(__DIR__, 3) . '/plugins/ms-teams/service/runner.php');
        $teamsEnv = $this->startTempRunner('ms-teams', $teamsRunnerCode);
        $teamsClient = new PluginSocketClient($teamsEnv['run_dir'], $teamsEnv['token_dir']);
        PluginManager::$socketClient = $teamsClient;

        $teamsHealth = $teamsClient->health('ms-teams');
        $this->assertTrue($teamsHealth['ok'], $teamsHealth['error']);

        // saveWebhookSettings mirrors keys into sys_plugin_settings for isolated runner consumption
        $saved = MsTeamsService::saveWebhookSettings([
            'teams_webhook_enabled'     => '1',
            'teams_webhook_url'         => 'https://firma.webhook.office.com/webhookb2/test',
            'teams_notify_missed_calls' => '0',
            'teams_notify_voicemail'    => '1',
            'teams_notify_fax'          => '1',
            'teams_mask_numbers'        => '1',
        ]);
        $this->assertTrue($saved['success']);
        $this->assertSame('1', PluginManager::getSetting('ms-teams', 'teams_webhook_enabled'));
        $this->assertSame('1', PluginManager::getSetting('ms-teams', 'teams_mask_numbers'));

        // call.missed is skipped cleanly by runner because teams_notify_missed_calls === '0'
        PluginManager::deliverEventToPlugin('ms-teams', 'call.missed', ['data' => ['caller' => '+905321112233']]);
        $this->assertSame('0', PluginManager::getSetting('ms-teams', '_error_streak', '0'));

        // Runner rejects private IP URL inside sendCard without external network calls
        $badCard = PluginManager::callServiceHook('ms-teams', 'sendCard', [
            'webhook_url' => 'https://127.0.0.1/private',
            'card'        => ['summary' => 'test'],
        ]);
        $this->assertFalse($badCard['ok'] ?? true);
        $this->assertSame('invalid_webhook_url', $badCard['error'] ?? null);
    }
}
