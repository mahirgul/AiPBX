<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/core/PluginManager.php';
require_once __DIR__ . '/../../src/core/PluginChat.php';
require_once __DIR__ . '/../../src/core/PluginTokenStore.php';

/**
 * PluginChat::notice(): only an enabled plugin that asked for "chat.notice" may send, what goes to
 * the chat service is checked and short, and a link reference is only kept when it looks right
 * and the plugin has a user page.
 */
final class PluginChatTest extends TestCase
{
    private const SLUG = 'chat-notice-test';
    private string $tmpDir = '';
    private mixed $prevCustomDir = false;
    /** @var list<array{url: string, payload: array<string, mixed>, token: string}> */
    private array $sent = [];
    private ?array $answer = ['success' => true, 'delivered' => true, 'conversation_id' => 7];

    protected function setUp(): void
    {
        $this->prevCustomDir = getenv('AIPBX_CUSTOM_PLUGINS_DIR');
        PluginChat::$transport = function (string $url, string $json, string $token): ?array {
            $this->sent[] = ['url' => $url, 'payload' => json_decode($json, true), 'token' => $token];
            return $this->answer;
        };
    }

    protected function tearDown(): void
    {
        PluginChat::$transport = null;
        if ($this->prevCustomDir === false) {
            putenv('AIPBX_CUSTOM_PLUGINS_DIR');
        } else {
            putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $this->prevCustomDir);
        }
        getDB()->prepare('DELETE FROM sys_plugins WHERE slug = ?')->execute([self::SLUG]);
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

    /** @param list<string> $scopes */
    private function plugin(array $scopes, ?array $userPage = ['label' => 'Support'], bool $enabled = true): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/aipbx-chat-notice-' . bin2hex(random_bytes(6));
        $dir = $this->tmpDir . '/' . self::SLUG;
        mkdir($dir . '/user', 0750, true);
        file_put_contents($dir . '/user/page.php', '<?php');
        $manifest = ['slug' => self::SLUG, 'name' => 'Chat Notice Test', 'version' => '1.0.0', 'author' => 'Test',
            'category' => 'integration', 'scopes' => $scopes, 'hooks' => $userPage === null ? [] : ['user_page' => $userPage]];
        file_put_contents($dir . '/plugin.json', json_encode($manifest, JSON_UNESCAPED_SLASHES));
        putenv('AIPBX_CUSTOM_PLUGINS_DIR=' . $this->tmpDir);
        getDB()->prepare("INSERT INTO sys_plugins (slug, name, version, source, enabled) VALUES (?, 'Chat Notice Test', '1.0.0', 'custom', ?)
            ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), source = 'custom'")->execute([self::SLUG, $enabled ? 1 : 0]);
        PluginManager::resetCache();
    }

    public function testScopeIsAcceptedForCustomPlugins(): void
    {
        self::assertSame(['chat.notice'], PluginTokenStore::validatePluginScopes(self::SLUG, ['chat.notice']));
    }

    public function testAPluginWithoutTheScopeOrDisabledMayNotSend(): void
    {
        $this->plugin([]);
        try {
            PluginChat::notice(self::SLUG, '1001', 'hello');
            self::fail('no scope: refused');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('chat.notice', $e->getMessage());
        }
        $this->plugin(['chat.notice'], ['label' => 'Support'], false);
        $this->expectException(RuntimeException::class);
        PluginChat::notice(self::SLUG, '1001', 'hello');
    }

    public function testNoticeGoesToTheChatServiceSignedAndChecked(): void
    {
        $this->plugin(['chat.notice'], ['label' => 'Support']);
        self::assertTrue(PluginChat::notice(self::SLUG, ' 1001 ', "  Ticket #42\0 answered  " . str_repeat('x', 400), 'ticket:42'));
        self::assertCount(1, $this->sent);
        $s = $this->sent[0];
        self::assertMatchesRegularExpression('#^http://127\.0\.0\.1:\d+/api/internal/app-notice$#', $s['url']);
        self::assertSame(hash_hmac('sha256', 'chat-internal:app-notice', PortalSecrets::mobileTokenSecret()), $s['token']);
        self::assertSame(['1001', self::SLUG, 'Support', true, 'ticket:42', false], [
            $s['payload']['extension'],
            $s['payload']['app'],
            $s['payload']['title'],
            $s['payload']['page'],
            $s['payload']['focus'],
            $s['payload']['mobile_inbox'],
        ]);
        self::assertStringStartsWith('Ticket #42 answered', $s['payload']['text']);
        self::assertSame(PluginChat::MAX_TEXT, mb_strlen($s['payload']['text']));
    }

    public function testExternalInboxPluginSetsMobileInboxFlag(): void
    {
        $this->plugin(['chat.notice'], ['label' => 'WhatsApp']);
        file_put_contents($this->tmpDir . '/' . self::SLUG . '/user/mobile_inbox.php', '<?php');
        $this->answer = ['success' => true, 'delivered' => false, 'direct_push' => true, 'conversation_id' => 0];
        self::assertTrue(PluginChat::notice(self::SLUG, '1001', 'Jane: Hello', '42'));
        self::assertCount(1, $this->sent);
        self::assertTrue($this->sent[0]['payload']['mobile_inbox']);
        self::assertSame('42', $this->sent[0]['payload']['focus']);

        $this->answer = ['success' => true, 'delivered' => true, 'conversation_id' => 7];
        self::assertTrue(PluginChat::notice(self::SLUG, '1001', 'No focus', ''));
        self::assertFalse($this->sent[1]['payload']['mobile_inbox']);
    }

    public function testBadInputIsNotSent(): void
    {
        $this->plugin(['chat.notice']);
        self::assertFalse(PluginChat::notice(self::SLUG, '10a1', 'hello'));
        self::assertFalse(PluginChat::notice(self::SLUG, '1', 'hello'));
        self::assertFalse(PluginChat::notice(self::SLUG, '1001', " \0 "));
        self::assertFalse(PluginChat::notice(self::SLUG, '1001', "\xff\xfe"));
        self::assertSame([], $this->sent);
    }

    public function testFocusNeedsTheRightShapeAndAUserPage(): void
    {
        $this->plugin(['chat.notice']);
        PluginChat::notice(self::SLUG, '1001', 'hello', '../admin?x=<b>');
        self::assertSame('', $this->sent[0]['payload']['focus']);

        $this->plugin(['chat.notice'], null);
        PluginChat::notice(self::SLUG, '1001', 'hello', 'ticket:42');
        self::assertSame('', $this->sent[1]['payload']['focus'], 'no user page: nothing to link to');
        self::assertFalse($this->sent[1]['payload']['page']);
        self::assertSame('Chat Notice Test', $this->sent[1]['payload']['title'], 'no user page: the plugin name');
    }

    public function testFalseWhenTheUserLeftOrTheChatIsDown(): void
    {
        $this->plugin(['chat.notice']);
        $this->answer = ['success' => true, 'delivered' => false, 'muted' => true];
        self::assertFalse(PluginChat::notice(self::SLUG, '1001', 'hello'));
        $this->answer = null;
        self::assertFalse(PluginChat::notice(self::SLUG, '1001', 'hello'));
        $this->answer = ['success' => false, 'error' => 'Too many notices.'];
        self::assertFalse(PluginChat::notice(self::SLUG, '1001', 'hello'));
    }
}
