<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../../src/asterisk_helper.php';
require_once __DIR__ . '/../../src/repositories/MyPhoneRepository.php';

final class ContactsFavoritesTest extends TestCase
{
    private PDO $db;
    private int $ownerId = 0;
    private int $targetId = 0;
    private int $faxId = 0;

    protected function setUp(): void
    {
        $this->db = getDB();
        $this->db->exec("DELETE FROM sys_users WHERE extension IN ('7411', '7412', '7413')");

        $ins = $this->db->prepare("INSERT INTO sys_users (username, password_hash, full_name, role, extension, extension_type, is_active, dnd_enabled)
            VALUES (?, '', ?, 'user', ?, ?, 1, ?)");
        $ins->execute(['favowner7411', 'Owner User', '7411', 'sip', 0]);
        $this->ownerId = (int) $this->db->lastInsertId();

        $ins->execute(['favtarget7412', 'Target User', '7412', 'sip', 1]);
        $this->targetId = (int) $this->db->lastInsertId();

        $ins->execute(['favfax7413', 'Fax Line', '7413', 'fax', 0]);
        $this->faxId = (int) $this->db->lastInsertId();
    }

    protected function tearDown(): void
    {
        $this->db->exec("DELETE FROM sys_users WHERE extension IN ('7411', '7412', '7413')");
    }

    public function testResolveUserPresencePrioritizesDndBusyRingingIdleAndUnknown(): void
    {
        $snapshot = [
            '3001-sip' => 'Not in use',
            '3002-webrtc' => 'In use',
            '3003-mob-webrtc' => 'Ringing',
        ];
        $this->assertSame('dnd', AsteriskHelper::resolveUserPresence($snapshot, '3001', true));
        $this->assertSame('available', AsteriskHelper::resolveUserPresence($snapshot, '3001', false));
        $this->assertSame('busy', AsteriskHelper::resolveUserPresence($snapshot, '3002', false));
        $this->assertSame('ringing', AsteriskHelper::resolveUserPresence($snapshot, '3003', false));
        $this->assertSame('offline', AsteriskHelper::resolveUserPresence($snapshot, '3999', false));
        $this->assertSame('standby', AsteriskHelper::resolveUserPresence($snapshot, '3999', false, true));
        $this->assertSame('dnd', AsteriskHelper::resolveUserPresence($snapshot, '3999', true, true));
        $this->assertSame('available', AsteriskHelper::resolveUserPresence($snapshot, '3001', false, true));
        $this->assertSame('unknown', AsteriskHelper::resolveUserPresence([], '3001', false));
        $this->assertSame('unknown', AsteriskHelper::resolveUserPresence([], '3001', false, true));
    }

    public function testToggleFavoriteAndDirectoryFiltering(): void
    {
        $this->assertNull(MyPhoneRepository::toggleFavorite($this->ownerId, $this->faxId), 'fax extensions cannot be favorited');
        $this->assertNull(MyPhoneRepository::toggleFavorite($this->ownerId, 0));

        $this->assertTrue(MyPhoneRepository::toggleFavorite($this->ownerId, $this->targetId));

        $contacts = MyPhoneRepository::getDirectoryContacts($this->ownerId);
        $byId = [];
        foreach ($contacts as $c) {
            $byId[$c['id']] = $c;
        }
        $this->assertArrayHasKey($this->targetId, $byId);
        $this->assertArrayNotHasKey($this->faxId, $byId);
        $this->assertTrue($byId[$this->targetId]['is_favorite']);
        $this->assertFalse($byId[$this->ownerId]['is_favorite']);

        $snapshot = MyPhoneRepository::getContactsSnapshot($this->ownerId);
        $this->assertGreaterThanOrEqual(1, $snapshot['counts']['favorites']);

        $this->assertFalse(MyPhoneRepository::toggleFavorite($this->ownerId, $this->targetId));
        $after = MyPhoneRepository::getDirectoryContacts($this->ownerId);
        foreach ($after as $c) {
            if ($c['id'] === $this->targetId) {
                $this->assertFalse($c['is_favorite']);
            }
        }
    }

    public function testToggleExternalFavoriteAndListing(): void
    {
        $this->assertNull(MyPhoneRepository::toggleExternalFavorite($this->ownerId, '1'));
        $added = MyPhoneRepository::toggleExternalFavorite($this->ownerId, '+90 532 111 22 33', 'Kemal ERP');
        $this->assertNotNull($added);
        $this->assertTrue($added['is_favorite']);
        $this->assertSame('+905321112233', $added['number']);

        $list = MyPhoneRepository::getExternalFavorites($this->ownerId);
        $this->assertCount(1, $list);
        $this->assertSame('+905321112233', $list[0]['number']);
        $this->assertSame('Kemal ERP', $list[0]['label']);

        $removed = MyPhoneRepository::toggleExternalFavorite($this->ownerId, '+905321112233', '');
        $this->assertNotNull($removed);
        $this->assertFalse($removed['is_favorite']);
        $this->assertSame([], MyPhoneRepository::getExternalFavorites($this->ownerId));
    }
}
