<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../auth.php';
require_once __DIR__ . '/../../src/core/PluginManager.php';
require_once __DIR__ . '/../../src/core/BaseController.php';
require_once __DIR__ . '/../../src/controllers/CcAgentController.php';

/**
 * user_page.chat_message_action (AiPBX 1.87+): who gets the action on chat messages (chat page and
 * the operator panel's mini chat), what the core passes on, and that a plugin cannot inject markup
 * or addresses.
 */
final class PluginChatMessageActionsTest extends TestCase
{
    use \ResetsSuperglobals;

    private const SLUG = 'chat-actions-test';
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
        $this->tmpDir = sys_get_temp_dir() . '/aipbx-chat-actions-' . bin2hex(random_bytes(6));
        $dir = $this->tmpDir . '/' . self::SLUG;
        mkdir($dir . '/user', 0750, true);
        file_put_contents($dir . '/user/page.php', '<?php');
        foreach ($files as $path => $content) {
            file_put_contents($dir . '/' . $path, $content);
        }
        file_put_contents($dir . '/plugin.json', json_encode([
            'slug' => self::SLUG, 'name' => 'Chat Actions Test', 'version' => '1.0.0', 'author' => 'Test',
            'category' => 'integration', 'hooks' => ['user_page' => $userPage],
        ], JSON_UNESCAPED_SLASHES));
        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $this->tmpDir);
        getDB()->prepare("INSERT INTO sys_plugins (slug, name, version, source, enabled) VALUES (?, 'Chat Actions Test', '1.0.0', 'custom', ?)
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

    public function testChatActionIsOfferedWithSafeLabelIconAndFixedAddress(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $this->plugin(['label' => 'Support', 'chat_message_action' => [
                'label' => "Open <b>ticket</b>\n" . str_repeat('x', 80),
                'icon' => 'fas fa-bug" onmouseover="alert(1)',
                'href' => 'https://evil.example/steal', // not a supported key: ignored
            ]]);
            $actions = $this->mine(PluginManager::chatMessageActions($this->user()));
            self::assertCount(1, $actions);
            self::assertSame(['slug', 'label', 'icon', 'href'], array_keys($actions[0]));
            self::assertSame('/apps/' . self::SLUG, $actions[0]['href']);
            self::assertSame('fas fa-share-square', $actions[0]['icon']);
            self::assertLessThanOrEqual(40, mb_strlen($actions[0]['label']));
            self::assertStringNotContainsString("\n", $actions[0]['label']);
            // The label is data for escapeHtml()/json_encode on the page, never markup the core builds from it.
            self::assertStringStartsWith('Open <b>ticket</b>', $actions[0]['label']);
        } finally {
            $db->rollBack();
        }
    }

    public function testNoActionForDisabledPluginHiddenPageOrMissingKey(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $this->plugin(['label' => 'Support', 'chat_message_action' => ['label' => 'Open ticket']], [], false);
            self::assertSame([], $this->mine(PluginManager::chatMessageActions($this->user())));
            $this->tearDown();

            $this->plugin(['label' => 'Support', 'chat_message_action' => ['label' => 'Open ticket']], [
                'user/visible.php' => '<?php return static fn (array $u, array $s): bool => false;',
            ]);
            self::assertSame([], $this->mine(PluginManager::chatMessageActions($this->user())));
            $this->tearDown();

            $this->plugin(['label' => 'Support', 'chat_message_action' => 'Open ticket']);
            self::assertSame([], $this->mine(PluginManager::chatMessageActions($this->user())), 'a string is not an action');
            $this->tearDown();

            $this->plugin(['label' => 'Support']);
            self::assertSame([], $this->mine(PluginManager::chatMessageActions($this->user())));
        } finally {
            $db->rollBack();
        }
    }

    public function testOperatorPagePassesActionsAsInertJsonAndSurvivesABrokenPlugin(): void
    {
        $m = new ReflectionMethod(CcAgentController::class, 'pluginActionsJs');
        $js = $m->invoke(null, 'CHAT_MESSAGE_ACTIONS', static fn (): array => [
            ['slug' => 'x', 'label' => '</script><script>alert(1)</script>', 'icon' => 'fas fa-x', 'href' => '/apps/x'],
        ]);
        self::assertStringStartsWith(' window.CHAT_MESSAGE_ACTIONS = [', $js);
        self::assertStringNotContainsString('</script>', $js);
        self::assertStringNotContainsString('<', $js);
        self::assertStringContainsString('\u003C\/script\u003E', $js);

        $broken = $m->invoke(null, 'CHAT_MESSAGE_ACTIONS', static function (): array {
            throw new RuntimeException('plugin exploded');
        });
        self::assertSame(' window.CHAT_MESSAGE_ACTIONS = [];', $broken);
    }
}
