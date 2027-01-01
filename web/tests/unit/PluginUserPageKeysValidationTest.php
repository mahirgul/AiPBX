<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/core/PluginArchiveInstaller.php';

/**
 * The optional keys inside hooks.user_page (AiPBX 1.87+: chat_message_action, call_action,
 * operator_summary) are checked when an archive is installed: objects only, safe icons only.
 */
final class PluginUserPageKeysValidationTest extends TestCase
{
    private const BASE = ['slug' => 'x', 'name' => 'X'];

    private static function safe(array $userPage): bool
    {
        return PluginArchiveInstaller::hasSafeManifestPresentation(self::BASE + ['hooks' => ['user_page' => ['label' => 'S'] + $userPage]]);
    }

    public function testWellFormedKeysAreAccepted(): void
    {
        self::assertTrue(self::safe([
            'chat_message_action' => ['label' => 'Open', 'icon' => 'fas fa-ticket-alt'],
            'call_action' => ['label' => 'Open', 'icon' => 'fas fa-ticket-alt'],
            'operator_summary' => ['label' => 'Open tickets', 'icon' => 'fas fa-list'],
        ]));
        self::assertTrue(self::safe(['call_action' => ['label' => 'Open']]), 'the icon is optional');
    }

    public function testUnsafeIconsAreRefused(): void
    {
        foreach (['chat_message_action', 'call_action', 'operator_summary'] as $key) {
            self::assertFalse(self::safe([$key => ['label' => 'Open', 'icon' => 'x" onclick="alert(1)']]), $key);
            self::assertFalse(self::safe([$key => ['label' => 'Open', 'icon' => ['fas', 'fa-x']]]), $key . ' array icon');
            self::assertFalse(self::safe([$key => ['label' => 'Open', 'icon' => str_repeat('a', 121)]]), $key . ' long icon');
        }
    }

    public function testNonObjectKeysAreRefused(): void
    {
        foreach (['chat_message_action', 'call_action', 'operator_summary'] as $key) {
            self::assertFalse(self::safe([$key => 'not an object']), $key);
            self::assertFalse(self::safe([$key => 1]), $key);
        }
    }
}
