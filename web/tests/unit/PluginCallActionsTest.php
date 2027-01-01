<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../auth.php';
require_once __DIR__ . '/../../src/core/PluginManager.php';
require_once __DIR__ . '/../../src/core/BaseController.php';
require_once __DIR__ . '/../../src/controllers/CcAgentController.php';
if (!defined('CC_DISPATCH_ACTIVE')) {
    define('CC_DISPATCH_ACTIVE', true);
}
require_once __DIR__ . '/../../api/cc_actions/cdrs.php';

/**
 * user_page.call_action (AiPBX 1.87+): who gets the action on calls of Call Center -> Operator,
 * that a plugin cannot inject markup or addresses, and the call data my_cdrs adds for it.
 */
final class PluginCallActionsTest extends TestCase
{
    use \ResetsSuperglobals;

    private const SLUG = 'call-actions-test';
    private string $tmpDir = '';
    private mixed $prevCustomDir = false;

    protected function setUp(): void
    {
        $this->prevCustomDir = getenv('AIPBX_CUSTOM_PLUGINS_DIR');
    }

    protected function tearDown(): void
    {
        if ($this->prevCustomDir === false) {
            putenv('AIPBX_CUSTOM_PLUGINS_DIR');
        } else {
            putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $this->prevCustomDir);
        }
        unset($GLOBALS['AIPBX_PLUGIN_LANG_DIRS'][self::SLUG]);
        PluginManager::resetCache();
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->tmpDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->tmpDir);
        }
    }

    /** A plugin in a temp folder; $files: path => content (relative to the plugin). */
    private function plugin(array $userPage, array $files = [], bool $enabled = true): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/aipbx-call-actions-' . bin2hex(random_bytes(6));
        $dir = $this->tmpDir . '/' . self::SLUG;
        mkdir($dir . '/user', 0750, true);
        file_put_contents($dir . '/user/page.php', '<?php');
        foreach ($files as $path => $content) {
            file_put_contents($dir . '/' . $path, $content);
        }
        file_put_contents($dir . '/plugin.json', json_encode([
            'slug' => self::SLUG, 'name' => 'Call Actions Test', 'version' => '1.0.0', 'author' => 'Test',
            'category' => 'integration', 'hooks' => ['user_page' => $userPage],
        ], JSON_UNESCAPED_SLASHES));
        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $this->tmpDir);
        getDB()->prepare("INSERT INTO sys_plugins (slug, name, version, source, enabled) VALUES (?, 'Call Actions Test', '1.0.0', 'custom', ?)
            ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), source = 'custom'")->execute([self::SLUG, $enabled ? 1 : 0]);
        PluginManager::resetCache();
    }

    private function user(): array
    {
        return ['id' => 1, 'role' => 'user', 'extension' => '1000'];
    }

    private function mine(array $list): array
    {
        return array_values(array_filter($list, static fn (array $a): bool => $a['slug'] === self::SLUG));
    }

    public function testCallActionIsOfferedWithSafeLabelIconAndFixedAddress(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $this->plugin(['label' => 'Support', 'call_action' => [
                'label' => "Open <img src=x onerror=alert(1)>\r\nticket",
                'icon' => 'fas fa-ticket" onclick="alert(1)',
                'href' => 'javascript:alert(1)', // not a supported key: ignored
            ]]);
            $actions = $this->mine(PluginManager::callActions($this->user()));
            self::assertCount(1, $actions);
            self::assertSame('/apps/' . self::SLUG, $actions[0]['href']);
            self::assertSame('fas fa-share-square', $actions[0]['icon']);
            self::assertStringNotContainsString("\n", $actions[0]['label']);
            self::assertLessThanOrEqual(40, mb_strlen($actions[0]['label']));
            self::assertSame([], $this->mine(PluginManager::chatMessageActions($this->user())), 'call_action is not a chat action');
        } finally {
            $db->rollBack();
        }
    }

    public function testNoCallActionForDisabledPluginHiddenPageOrWrongShape(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $this->plugin(['label' => 'Support', 'call_action' => ['label' => 'Open ticket']], [], false);
            self::assertSame([], $this->mine(PluginManager::callActions($this->user())));
            $this->tearDown();

            $this->plugin(['label' => 'Support', 'call_action' => ['label' => 'Open ticket']], [
                'user/visible.php' => '<?php return static fn (array $u, array $s): bool => false;',
            ]);
            self::assertSame([], $this->mine(PluginManager::callActions($this->user())));
            $this->tearDown();

            $this->plugin(['label' => 'Support', 'call_action' => true]);
            self::assertSame([], $this->mine(PluginManager::callActions($this->user())));
        } finally {
            $db->rollBack();
        }
    }

    public function testRecentCallsNameTheOtherPartyAndTheQueue(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $db->exec("INSERT INTO sys_users (username, password_hash, full_name, role, extension, extension_type, is_active)
                VALUES ('ca_test_anna', 'hash', 'Anna Test', 'user', '78901', 'sip', 1)");
            $db->prepare("INSERT INTO pbx_queues (queue_name, title, is_active, members_json) VALUES (?, ?, 1, '[]')")
                ->execute(['q-ca-test', 'Support <b>desk</b>']);
            $rows = ccCdrCallParties($db, [
                ['caller_num' => '78901', 'agent_extension' => '78900', 'queue_name' => 'q-ca-test'],   // a colleague called me
                ['caller_num' => '78900', 'agent_extension' => '78901', 'queue_name' => 'internal'],    // I called a colleague
                ['caller_num' => '78900', 'agent_extension' => '0399999', 'queue_name' => 'did:0399999'], // I called out
            ], '78900');
            self::assertSame(['in', '78901', 'Anna Test', 'Support <b>desk</b>'],
                [$rows[0]['direction'], $rows[0]['peer'], $rows[0]['peer_name'], $rows[0]['queue_title']]);
            self::assertSame(['out', '78901', 'Anna Test', ''],
                [$rows[1]['direction'], $rows[1]['peer'], $rows[1]['peer_name'], $rows[1]['queue_title']]);
            self::assertSame(['out', '0399999', ''], [$rows[2]['direction'], $rows[2]['peer'], $rows[2]['queue_title']]);
            self::assertSame([], ccCdrCallParties($db, [], '78900'));
        } finally {
            $db->rollBack();
        }
    }

    public function testRecentCallsShowEachCallOnceWithTheAnsweredLeg(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $ins = $db->prepare("INSERT INTO asteriskcdr (calldate, clid, src, dst, dcontext, channel, dstchannel, lastapp, lastdata, duration, billsec, disposition, amaflags, accountcode, uniqueid, userfield, peeraccount, linkedid)
                VALUES (?, '', ?, ?, 'from-internal-pbx', ?, ?, 'Dial', '', ?, ?, ?, 3, '', ?, '', '', ?)");
            // One call that rang the desk phone and the web phone: two legs, one answered.
            $ins->execute(['2026-03-12 10:00:00', '78951', '78950', 'PJSIP/78951-sip-1', 'PJSIP/78950-sip-2', 2, 0, 'NO ANSWER', '7895.1', '7895.1']);
            $ins->execute(['2026-03-12 10:00:00', '78951', '78950', 'PJSIP/78951-sip-1', 'PJSIP/78950-webrtc-3', 84, 82, 'ANSWERED', '7895.1', '7895.1']);
            // A missed call that rang two devices: one row, the longer leg.
            $ins->execute(['2026-03-12 11:00:00', '78952', '78950', 'PJSIP/78952-sip-4', 'PJSIP/78950-sip-5', 3, 0, 'NO ANSWER', '7895.2', '7895.2']);
            $ins->execute(['2026-03-12 11:00:00', '78952', '78950', 'PJSIP/78952-sip-4', 'PJSIP/78950-webrtc-6', 5, 0, 'NO ANSWER', '7895.2', '7895.2']);
            // Another extension's call is not listed for 78950.
            $ins->execute(['2026-03-12 12:00:00', '78953', '78954', 'PJSIP/78953-sip-7', 'PJSIP/78954-sip-8', 9, 7, 'ANSWERED', '7895.3', '7895.3']);

            $p = ccRecentCallsPage($db, '78950', 1, 10);
            self::assertSame(2, $p['total'], 'calls, not legs');
            self::assertSame(1, $p['total_pages']);
            self::assertSame(['7895.2', '7895.1'], array_column($p['rows'], 'call_id'), 'newest first, once each');
            self::assertSame(['NO ANSWER', 5], [$p['rows'][0]['status'], (int) $p['rows'][0]['duration']], 'the longer missed leg');
            self::assertSame(['ANSWERED', 82], [$p['rows'][1]['status'], (int) $p['rows'][1]['billsec']], 'the answered leg wins');

            $second = ccRecentCallsPage($db, '78950', 2, 1);
            self::assertSame(['7895.1'], array_column($second['rows'], 'call_id'), 'pages count calls');
            self::assertSame(2, $second['total_pages']);

            $all = ccRecentCallsPage($db, null, 1, 50);
            $ids = array_column($all['rows'], 'call_id');
            self::assertContains('7895.3', $ids, 'every call for someone who sees all');
            self::assertSame(1, count(array_keys($ids, '7895.1', true)));
        } finally {
            $db->rollBack();
        }
    }

    public function testOperatorPagePassesCallActionsAsInertJson(): void
    {
        $m = new ReflectionMethod(CcAgentController::class, 'pluginActionsJs');
        $js = $m->invoke(null, 'CALL_ACTIONS', static fn (): array => [
            ['slug' => 'x', 'label' => "'\"</script>", 'icon' => 'fas fa-x', 'href' => '/apps/x'],
        ]);
        self::assertStringStartsWith(' window.CALL_ACTIONS = [', $js);
        self::assertStringNotContainsString('<', $js);
        self::assertStringNotContainsString("'", $js);
    }
}
