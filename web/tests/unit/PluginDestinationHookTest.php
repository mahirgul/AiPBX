<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PBX\Destinations\DestinationRegistry;
use PBX\Destinations\PBXPluginDestinationInterface;

require_once dirname(__DIR__, 2) . '/tests/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
require_once dirname(__DIR__, 2) . '/src/internal_numbers.php';
require_once dirname(__DIR__, 2) . '/modules/destinations/DestinationRegistry.php';

/**
 * Verifies the core plugin destination extension point (`PBXPluginDestinationInterface`):
 * registration, sanitizeDestType allowlisting, dialplan generation, internal-number
 * listing & conflict detection, and safe hangup fallback when unregistered.
 */
final class PluginDestinationHookTest extends TestCase
{
    protected function setUp(): void
    {
        Fixtures::load();
        DestinationRegistry::reset();
    }

    protected function tearDown(): void
    {
        DestinationRegistry::reset();
    }

    private function makeStubDestination(): PBXPluginDestinationInterface
    {
        return new class implements PBXPluginDestinationInterface {
            public function getKey(): string { return 'test_visual_ivr'; }
            public function getName(): string { return 'Visual IVR (Test)'; }
            public function getBadgeClass(): string { return 'badge-purple'; }
            public function getOptions(): array { return [['id' => '7', 'name' => 'Main Visual Flow (v1)']]; }
            public function resolve($agi, string $destId): array { return ['type' => 'test_visual_ivr', 'id' => $destId]; }
            public function buildDialplanLines(string $destId, string $origDid = '', int $depth = 0): string
            {
                $id = (int) $destId;
                return $id > 0 ? " same => n,Goto(aipbx-plg-visual-ivr-{$id},s,1)" : '';
            }
            public function getInternalNumberSourceKey(): string { return 'test_visual_ivr'; }
            public function getInternalNumberUiLabel(): string { return 'Visual IVR'; }
            public function getInternalNumbers(): array
            {
                return [['id' => 7, 'number' => '8807', 'label' => 'Main Visual Flow', 'dest_id' => '7']];
            }
            public function getAllInternalNumbers(): array
            {
                return [
                    ['id' => 7, 'number' => '8807', 'label' => 'Main Visual Flow'],
                    ['id' => 8, 'number' => '8808', 'label' => 'Draft Visual Flow'],
                ];
            }
        };
    }

    public function testRegisteredPluginDestinationWorksEndToEnd(): void
    {
        DestinationRegistry::init();
        $stub = $this->makeStubDestination();
        DestinationRegistry::register($stub);

        // 1. Registered in DestinationRegistry & sanitizeDestType allows it
        $this->assertSame('test_visual_ivr', sanitizeDestType('test_visual_ivr'));
        $this->assertSame('badge-purple', DestinationRegistry::badgeClassFor('test_visual_ivr'));
        $this->assertSame([['id' => '7', 'name' => 'Main Visual Flow (v1)']], DestinationRegistry::getOptionsFor('test_visual_ivr'));

        // 2. Dialplan builder dispatches to plugin destination lines
        $lines = buildDestinationLines('test_visual_ivr', '7');
        $this->assertStringContainsString('Goto(aipbx-plg-visual-ivr-7,s,1)', $lines);

        // 3. Internal numbers list includes active published plugin number and compiles it
        $entries = internalNumberEntries();
        $matched = array_values(array_filter($entries, static fn(array $e): bool => $e['number'] === '8807'));
        $this->assertCount(1, $matched);
        $this->assertSame('test_visual_ivr', $matched[0]['dest_type']);

        $conf = buildInternalNumbersConf($entries);
        $this->assertStringContainsString('exten => 8807,1,', $conf);
        $this->assertStringContainsString('Goto(aipbx-plg-visual-ivr-7,s,1)', $conf);

        // 4. Conflict detection catches both published (8807) and draft (8808) numbers
        $this->assertSame('Visual IVR: Main Visual Flow', internalNumberOwner('8807'));
        $this->assertSame('Visual IVR: Draft Visual Flow', internalNumberOwner('8808'));
        // Skipping own source + id allows saving without self-conflict
        $this->assertNull(internalNumberOwner('8807', 'test_visual_ivr', 7));

        // 5. Batch conflict checker matches single checker
        $batch = internalNumberOwners(['8807', '8808', '8999']);
        $this->assertSame('Visual IVR: Main Visual Flow', $batch['8807'] ?? null);
        $this->assertSame('Visual IVR: Draft Visual Flow', $batch['8808'] ?? null);
        $this->assertArrayNotHasKey('8999', $batch);
    }

    public function testUnregisteredPluginDestinationFailsClosedToHangup(): void
    {
        DestinationRegistry::reset();
        $this->assertSame('hangup', sanitizeDestType('test_visual_ivr'));
        $this->assertSame('hangup', sanitizeDestType("test_visual_ivr\n[evil]"));
        $lines = buildDestinationLines('test_visual_ivr', '7');
        $this->assertStringContainsString('Hangup()', $lines);
    }

    public function testInvalidPluginBadgeClassFallsBackToBadgeInfo(): void
    {
        DestinationRegistry::init();
        DestinationRegistry::register(new class implements PBXPluginDestinationInterface {
            public function getKey(): string { return 'test_bad_badge'; }
            public function getName(): string { return 'Bad Badge'; }
            public function getBadgeClass(): string { return 'badge-info" onclick="alert(1)'; }
            public function getOptions(): array { return []; }
            public function resolve($agi, string $destId): array { return []; }
            public function buildDialplanLines(string $destId, string $origDid = '', int $depth = 0): string { return ''; }
            public function getInternalNumberSourceKey(): string { return 'test_bad_badge'; }
            public function getInternalNumberUiLabel(): string { return 'Bad Badge'; }
            public function getInternalNumbers(): array { return []; }
            public function getAllInternalNumbers(): array { return []; }
        });
        $this->assertSame('badge-info', DestinationRegistry::badgeClassFor('test_bad_badge'));
    }
}
