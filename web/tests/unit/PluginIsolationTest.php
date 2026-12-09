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

    protected function setUp(): void
    {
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
                @proc_close($proc);
            }
        }
        $this->procs = [];
        PluginManager::$socketClient = null;
        PrivHelper::$fake = null;
        putenv('AIPBX_CUSTOM_PLUGINS_DIR');
        PluginManager::resetCache();
        try {
            $db = getDB();
            $db->prepare('DELETE FROM sys_plugins WHERE slug = ?')->execute(['iso-sample']);
            $db->prepare('DELETE FROM sys_plugin_settings WHERE plugin_slug = ?')->execute(['iso-sample']);
            $db->prepare('DELETE FROM sys_plugin_kv WHERE plugin_slug = ?')->execute(['iso-sample']);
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
        $cmd = sprintf(
            'php %s --plugin=%s --entry=%s --socket=%s --token-file=%s',
            escapeshellarg($runner),
            escapeshellarg($slug),
            escapeshellarg($entryFile),
            escapeshellarg($sockPath),
            escapeshellarg($tokenFile)
        );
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
}
