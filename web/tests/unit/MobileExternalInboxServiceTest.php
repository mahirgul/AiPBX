<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/services/MobileExternalInboxService.php';

final class MobileExternalInboxServiceTest extends TestCase
{
    public function testNormalizeChannelMetaSanitizesIconColorAndCapabilities(): void
    {
        $meta = MobileExternalInboxService::normalizeChannelMeta('whatsapp', [
            'label'        => 'WhatsApp Business',
            'icon'         => 'whatsapp',
            'color'        => '#25D366',
            'capabilities' => ['attachments', 'templates', 'BAD-CAP!', 'attachments'],
            'accounts'     => [
                ['id' => 3, 'label' => 'Sales', 'address' => '+905551112233'],
            ],
        ]);
        $this->assertSame('whatsapp', $meta['slug']);
        $this->assertSame('WhatsApp Business', $meta['label']);
        $this->assertSame('whatsapp', $meta['icon']);
        $this->assertSame('#25D366', $meta['color']);
        $this->assertSame(['attachments', 'templates'], $meta['capabilities']);
        $this->assertCount(1, $meta['accounts']);
        $this->assertSame('3', $meta['accounts'][0]['id']);

        $fallback = MobileExternalInboxService::normalizeChannelMeta('custom', [
            'icon'  => '../../evil',
            'color' => 'javascript:alert(1)',
        ]);
        $this->assertSame('chat', $fallback['icon']);
        $this->assertSame('#2563EB', $fallback['color']);
    }

    public function testNormalizeThreadMapsProviderStatusesAndSortsNewestFirst(): void
    {
        $tg = ['slug' => 'telegram', 'label' => 'Telegram', 'icon' => 'telegram', 'color' => '#0088CC'];
        $wa = ['slug' => 'whatsapp', 'label' => 'WhatsApp', 'icon' => 'whatsapp', 'color' => '#25D366'];

        $t1 = MobileExternalInboxService::normalizeThread($tg, [
            'id'              => 10,
            'status'          => 'queued',
            'last_message_at' => '2026-12-25 10:00:00',
            'unread_count'    => 1,
        ]);
        $t2 = MobileExternalInboxService::normalizeThread($tg, [
            'id'              => 11,
            'status'          => 'resolved',
            'last_message_at' => '2026-12-25 09:00:00',
            'unread_count'    => -5,
        ]);
        $t3 = MobileExternalInboxService::normalizeThread($wa, [
            'thread_id'       => '20',
            'status'          => 'assigned',
            'assigned_user_id'=> 7,
            'last_message_at' => '2026-12-25 11:00:00',
            'unread_count'    => 3,
            'window_open'     => false,
        ]);

        $this->assertSame('unassigned', $t1['status']);
        $this->assertSame('closed', $t2['status']);
        $this->assertSame(0, $t2['unread_count']);
        $this->assertFalse($t3['window_open']);

        $sorted = MobileExternalInboxService::sortThreads([$t1, $t2, $t3]);
        $this->assertSame(['20', '10', '11'], array_column($sorted, 'thread_id'));
    }

    public function testSanitizeFilenameStripsTraversalAndSpecialChars(): void
    {
        $this->assertSame('invoice_2026.pdf', MobileExternalInboxService::sanitizeFilename('../../invoice 2026.pdf'));
        $this->assertSame('attachment', MobileExternalInboxService::sanitizeFilename('...'));
    }

    public function testReadOnlyDetection(): void
    {
        $this->assertTrue(MobileExternalInboxService::isReadOnlyUser(['role' => 'read_only_admin']));
        $this->assertFalse(MobileExternalInboxService::isReadOnlyUser(['role' => 'admin']));
        $this->assertFalse(MobileExternalInboxService::isReadOnlyUser(['role' => 'user']));
    }
}
