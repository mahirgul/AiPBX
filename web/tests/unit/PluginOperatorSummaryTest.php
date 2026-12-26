<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../auth.php';
require_once __DIR__ . '/../../src/core/PluginManager.php';

/**
 * user_page.operator_summary (AiPBX 1.87+): who gets the card on Call Center -> Operator, how the
 * core cleans what user/summary.php returns, and that a plugin cannot inject markup or links.
 */
final class PluginOperatorSummaryTest extends TestCase
{
    use \ResetsSuperglobals;

    private const SLUG = 'summary-test';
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
        $this->tmpDir = sys_get_temp_dir() . '/aipbx-summary-' . bin2hex(random_bytes(6));
        $dir = $this->tmpDir . '/' . self::SLUG;
        mkdir($dir . '/user', 0750, true);
        file_put_contents($dir . '/user/page.php', '<?php');
        foreach ($files as $path => $content) {
            file_put_contents($dir . '/' . $path, $content);
        }
        file_put_contents($dir . '/plugin.json', json_encode([
            'slug' => self::SLUG, 'name' => 'Summary Test', 'version' => '1.0.0', 'author' => 'Test',
            'category' => 'integration', 'hooks' => ['user_page' => $userPage],
        ], JSON_UNESCAPED_SLASHES));
        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $this->tmpDir);
        getDB()->prepare("INSERT INTO sys_plugins (slug, name, version, source, enabled) VALUES (?, 'Summary Test', '1.0.0', 'custom', ?)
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

    public function testOperatorSummaryIsCleanedAndLinksStayOnThePluginPage(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $items = var_export([
                ['title' => "T1 <script>alert(1)</script>\n", 'subtitle' => str_repeat('s', 300), 'badge' => 'new', 'focus' => 'LAB-1'],
                ['title' => 'T2', 'focus' => 'https://evil.example/x'],
                ['title' => 'T3', 'focus' => '../../admin'],
                ['title' => 'T4', 'focus' => ['nested']],
                'not an item',
            ], true);
            $more = str_repeat("['title' => 'more', 'focus' => 'M-1'],", 20);
            $this->plugin(['label' => 'Support', 'operator_summary' => ['label' => 'Open tickets', 'icon' => 'fas fa-ticket-alt']], [
                'user/summary.php' => "<?php return static fn (string \$slug, array \$s, array \$u): array => ['count' => '37', 'items' => array_merge({$items}, [{$more}])];",
            ]);
            $cards = $this->mine(PluginManager::operatorSummaryCards($this->user()));
            self::assertCount(1, $cards);
            self::assertSame('/apps/' . self::SLUG . '?summary=1', $cards[0]['url']);
            self::assertSame('fas fa-ticket-alt', $cards[0]['icon']);

            $sum = PluginManager::operatorSummary(self::SLUG, $this->user());
            self::assertNotNull($sum);
            self::assertSame(37, $sum['count']);
            self::assertCount(10, $sum['items']);
            self::assertSame('/apps/' . self::SLUG . '?focus=LAB-1', $sum['items'][0]['href']);
            self::assertStringNotContainsString("\n", $sum['items'][0]['title']);
            self::assertSame(120, mb_strlen($sum['items'][0]['subtitle']));
            foreach ([1, 2, 3] as $i) {
                self::assertSame('/apps/' . self::SLUG, $sum['items'][$i]['href'], 'refused reference ' . $i);
            }
        } finally {
            $db->rollBack();
        }
    }

    public function testNoSummaryWithoutFileOrKeyAndSummaryCannotBeForcedOnAnotherPlugin(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $this->plugin(['label' => 'Support', 'operator_summary' => ['label' => 'Open tickets']]);
            self::assertSame([], $this->mine(PluginManager::operatorSummaryCards($this->user())));
            self::assertNull(PluginManager::operatorSummary(self::SLUG, $this->user()));
            $this->tearDown();

            $this->plugin(['label' => 'Support'], ['user/summary.php' => '<?php return static fn (): array => ["count" => 1];']);
            self::assertNull(PluginManager::operatorSummary(self::SLUG, $this->user()), 'a summary file without the manifest key is not used');
        } finally {
            $db->rollBack();
        }
    }

    public function testNoCardForDisabledPluginHiddenPageOrMissingKey(): void
    {
        $db = getDB();
        $db->beginTransaction();
        $summary = ['user/summary.php' => '<?php return static fn (string $s, array $c, array $u): array => ["count" => 1, "items" => []];'];
        try {
            $this->plugin(['label' => 'Support', 'operator_summary' => ['label' => 'Open tickets']], $summary, false);
            self::assertSame([], $this->mine(PluginManager::operatorSummaryCards($this->user())));
            self::assertNull(PluginManager::operatorSummary(self::SLUG, $this->user()));
            $this->tearDown();

            $this->plugin(['label' => 'Support', 'operator_summary' => ['label' => 'Open tickets']], $summary + [
                'user/visible.php' => '<?php return static fn (array $u, array $s): bool => false;',
            ]);
            self::assertSame([], $this->mine(PluginManager::operatorSummaryCards($this->user())));
            self::assertNull(PluginManager::operatorSummary(self::SLUG, $this->user()), 'hidden page: no summary either');
            $this->tearDown();

            $this->plugin(['label' => 'Support', 'operator_summary' => 'Open tickets'], $summary);
            self::assertSame([], $this->mine(PluginManager::operatorSummaryCards($this->user())), 'a string is not a card');
        } finally {
            $db->rollBack();
        }
    }

    public function testNonArrayAnswerGivesNoSummary(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $this->plugin(['label' => 'Support', 'operator_summary' => ['label' => 'Open tickets']], [
                'user/summary.php' => '<?php return static fn (string $s, array $c, array $u): string => "<b>html</b>";',
            ]);
            self::assertNull(PluginManager::operatorSummary(self::SLUG, $this->user()));
        } finally {
            $db->rollBack();
        }
    }
}
